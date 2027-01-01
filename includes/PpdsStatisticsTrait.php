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

    private function ppdsStatisticsSurvivalYear(): int
    {
        $default = (int) date('Y') - 20;
        $year = (int) $this->getPreference(self::PREF_STATS_SURVIVAL_YEAR, (string) $default);

        return $year >= 1000 && $year <= $default ? $year : $default;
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
        $settings = [
            'page_enabled' => $this->ppdsStatisticsPageEnabled() ? '1' : '',
            'survival_year' => $this->ppdsStatisticsSurvivalYear(),
        ];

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
        $survival_year = (int) ($body['stats_survival_year'] ?? 0);

        if ($survival_year >= 1000 && $survival_year <= (int) date('Y') - 20) {
            $this->setPreference(self::PREF_STATS_SURVIVAL_YEAR, (string) $survival_year);
        }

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
        $active_theme = $query_params['theme'] ?? 'demography';

        return $this->viewResponse($this->name() . '::statistics', [
            'title' => I18N::translate('Statistiques de l’arbre'),
            'tree' => $tree,
            'statistics' => $this->ppdsStatisticsData($tree),
            'statistics_url' => $this->ppdsUrl(self::ROUTE_STATISTICS_URL, ['tree' => $tree->name()]),
            'active_theme' => is_string($active_theme) ? $active_theme : 'demography',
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

        return 'ppds-statistics|' . $tree->id() . '|' . Auth::accessLevel($tree) . '|' . (Auth::check() ? 'member' : 'visitor') . '|' . I18N::languageTag() . '|' . md5(serialize($settings)) . '|' . md5($root) . '|' . $version . '|' . date('Y') . '|' . (int) filemtime(__FILE__) . '|' . (int) filemtime(__DIR__ . '/PpdsStatisticsExtendedTrait.php');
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
            'family_records' => null,
            'name_records' => null,
            'mobility' => null,
            'calendar_records' => null,
            'tree_structure' => null,
            'acts_sources' => null,
            'professions' => null,
            'generation_records' => null,
            'technical_records' => null,
            'extended_records' => null,
            'weekday_century' => null,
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

        if ($this->ppdsStatisticsCanView('records')) {
            $data['family_records'] = $this->ppdsStatisticsFamilyRecords($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('name_records')) {
            $data['name_records'] = $this->ppdsStatisticsNameRecords($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('mobility')) {
            $data['mobility'] = $this->ppdsStatisticsMobility($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('calendar_records')) {
            $data['calendar_records'] = $this->ppdsStatisticsCalendarRecords($individuals, $families);
            $data['weekday_century'] = $this->ppdsStatisticsWeekdayCentury($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('tree_structure')) {
            $data['tree_structure'] = $this->ppdsStatisticsTreeStructure($tree, $individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('acts_sources')) {
            $data['acts_sources'] = $this->ppdsStatisticsActsSources($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('professions')) {
            $data['professions'] = $this->ppdsStatisticsProfessions($individuals);
        }

        if ($this->ppdsStatisticsCanView('generation_records')) {
            $data['generation_records'] = $this->ppdsStatisticsGenerationRecords($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('technical_records')) {
            $data['technical_records'] = $this->ppdsStatisticsTechnicalRecords($individuals, $families);
        }

        if ($this->ppdsStatisticsCanView('extended_records')) {
            $data['extended_records'] = $this->ppdsStatisticsExtendedRecords($individuals, $families);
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
            $christening = $this->ppdsStatisticsEvent($gedcom, 'CHR');
            $baptism = $this->ppdsStatisticsEvent($gedcom, 'BAPM');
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
                'birth_civil_source' => $birth['civil_source'],
                'birth_gps' => $birth['gps'],
                'birth_latitude' => $birth['latitude'],
                'birth_longitude' => $birth['longitude'],
                'birth_events' => $birth['events'],
                'death' => $death['date'],
                'death_date_text' => $death['date_text'],
                'death_place' => $death['place'],
                'death_source' => $death['source'],
                'death_civil_source' => $death['civil_source'],
                'death_gps' => $death['gps'],
                'death_latitude' => $death['latitude'],
                'death_longitude' => $death['longitude'],
                'death_events' => $death['events'],
                'burial' => $burial['date'],
                'burial_events' => $burial['events'],
                'cremation' => $cremation['date'],
                'cremation_events' => $cremation['events'],
                'christening' => $christening['date'],
                'christening_date_text' => $christening['date_text'],
                'christening_events' => $christening['events'],
                'baptism' => $baptism['date'],
                'baptism_date_text' => $baptism['date_text'],
                'baptism_events' => $baptism['events'],
                'alternate_names' => $this->ppdsStatisticsAlternateNames($gedcom),
                'media_count' => $this->ppdsStatisticsMediaCount($gedcom),
                'officiants' => $this->ppdsStatisticsNamedLinks($gedcom, ['OFFI']),
                'occupation' => $this->ppdsStatisticsOccupation($gedcom),
                'occupations' => $this->ppdsStatisticsOccupations($gedcom),
                'source' => $source_count > 0,
                'source_count' => $source_count,
                'witnesses' => $this->ppdsStatisticsNamedLinks($gedcom),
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
                'marriage_civil_source' => $marriage['civil_source'],
                'marriage_gps' => $marriage['gps'],
                'marriage_latitude' => $marriage['latitude'],
                'marriage_longitude' => $marriage['longitude'],
                'marriage_events' => $marriage['events'],
                'witnesses' => $this->ppdsStatisticsNamedLinks($gedcom),
                'officiants' => $this->ppdsStatisticsNamedLinks($gedcom, ['OFFI']),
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

    private function ppdsStatisticsAlternateNames(string $gedcom): array
    {
        $names = [];

        if (preg_match_all('/\n1 NAME\s+([^\r\n]+)/', $gedcom, $matches) !== false) {
            foreach (array_slice($matches[1], 1) as $value) {
                $value = trim($value);

                if ($value === '') {
                    continue;
                }

                if (preg_match('/^(.*?)\//u', $value, $parts) === 1) {
                    $name = trim($parts[1]);
                } else {
                    $name = trim(str_replace('/', '', $value));
                }

                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        if (preg_match_all('/^[1-9] NICK\s+([^\r\n]+)/m', $gedcom, $matches) !== false) {
            foreach ($matches[1] as $name) {
                $name = trim(str_replace('/', '', $name));

                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function ppdsStatisticsMediaCount(string $gedcom): int
    {
        return preg_match_all('/^[1-9] OBJE(?:\s|$)/m', $gedcom, $matches) ?: 0;
    }

    private function ppdsStatisticsOccupation(string $gedcom): string
    {
        if (preg_match('/\n1 OCCU\s+([^\r\n]+)/', $gedcom, $match) === 1) {
            return trim($match[1]);
        }

        return '';
    }

    private function ppdsStatisticsOccupations(string $gedcom): array
    {
        $occupations = [];

        if (preg_match_all('/\n1 OCCU\s+([^\r\n]+)/', $gedcom, $matches) !== false) {
            foreach ($matches[1] as $occupation) {
                $occupation = trim((string) preg_replace('/\s+/u', ' ', $occupation));

                if ($occupation !== '') {
                    $occupations[] = $occupation;
                }
            }
        }

        return array_values(array_unique($occupations));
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

    private function ppdsStatisticsCivilSource(string $block): bool
    {
        return preg_match('/^[2-9] SOUR[^\r\n]*(?:acte|état civil|registre|paroiss)/im', $block) === 1;
    }

    private function ppdsStatisticsNamedLinks(string $gedcom, array $tags = ['WITN', 'GODP']): array
    {
        $names = [];
        $tags = array_values(array_filter($tags, static fn (string $tag): bool => $tag !== ''));

        if ($tags === []) {
            return $names;
        }

        $pattern = '/^[1-9] (?:' . implode('|', array_map(static fn (string $tag): string => preg_quote($tag, '/'), $tags)) . ')\s+([^\r\n]+)/m';

        if (preg_match_all($pattern, $gedcom, $matches) !== false) {
            foreach ($matches[1] as $name) {
                $name = trim(str_replace('/', '', $name));

                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function ppdsStatisticsEvent(string $gedcom, string $tag): array
    {
        $result = ['date' => null, 'date_text' => '', 'place' => '', 'source' => false, 'civil_source' => false, 'gps' => false, 'latitude' => null, 'longitude' => null, 'events' => []];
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
                'civil_source' => $this->ppdsStatisticsCivilSource($block),
                'gps' => preg_match('/^[2-9] LATI\s+\S+/m', $block) === 1 && preg_match('/^[2-9] LONG\s+\S+/m', $block) === 1,
                'latitude' => null,
                'longitude' => null,
            ];

            if (preg_match('/\n2 DATE\s+([^\r\n]+)/', $block, $date_match) === 1) {
                $event['date_text'] = trim($date_match[1]);
                $event['date'] = new Date($event['date_text']);
            }

            if (preg_match('/\n2 PLAC\s+([^\r\n]+)/', $block, $place_match) === 1) {
                $event['place'] = trim($place_match[1]);
            }

            if (preg_match('/^[2-9] LATI\s+(-?\d+(?:[.,]\d+)?)/m', $block, $latitude_match) === 1
                && preg_match('/^[2-9] LONG\s+(-?\d+(?:[.,]\d+)?)/m', $block, $longitude_match) === 1) {
                $latitude = (float) str_replace(',', '.', $latitude_match[1]);
                $longitude = (float) str_replace(',', '.', $longitude_match[1]);

                if (abs($latitude) <= 90 && abs($longitude) <= 180) {
                    $event['latitude'] = $latitude;
                    $event['longitude'] = $longitude;
                    $event['gps'] = true;
                } else {
                    $event['gps'] = false;
                }
            }

            $result['events'][] = $event;

            if ($event['date'] !== null && ($result['date'] === null || (!$result['date']->isOK() && $event['date']->isOK()))) {
                $result['date'] = $event['date'];
                $result['date_text'] = $event['date_text'];
            }

            if ($result['place'] === '' && $event['place'] !== '') {
                $result['place'] = $event['place'];
            }

            if ($result['latitude'] === null && $event['latitude'] !== null) {
                $result['latitude'] = $event['latitude'];
                $result['longitude'] = $event['longitude'];
            }

            $result['source'] = $result['source'] || $event['source'];
            $result['civil_source'] = $result['civil_source'] || $event['civil_source'];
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

    private function ppdsStatisticsExactAge(?Date $birth, ?Date $event): ?float
    {
        $birth_day = $this->ppdsStatisticsExactDay($birth);
        $event_day = $this->ppdsStatisticsExactDay($event);

        if ($birth_day === null || $event_day === null || $event_day < $birth_day) {
            return null;
        }

        return ($event_day - $birth_day) / 365.25;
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

    private function ppdsStatisticsExactDateParts(?Date $date, string $text): ?array
    {
        if ($date === null || !$date->isOK() || $date->minimumJulianDay() !== $date->maximumJulianDay()) {
            return null;
        }

        $months = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];

        if (preg_match('/^(\d{1,2})\s+([A-Z]{3})\s+(\d{4})$/i', strtoupper(trim($text)), $match) === 1 && isset($months[$match[2]])) {
            return [(int) $match[3], $months[$match[2]], (int) $match[1]];
        }

        if (method_exists($date, 'minimumDate')) {
            $parts = $date->minimumDate();

            if (isset($parts->year, $parts->month, $parts->day) && $parts->day > 0) {
                return [(int) $parts->year, (int) $parts->month, (int) $parts->day];
            }
        }

        return null;
    }

    private function ppdsStatisticsCalendarRecords(array $individuals, array $families): array
    {
        $holidays = ['01-01', '05-01', '05-08', '07-14', '11-11', '12-25'];
        $holiday_births = 0;
        $exact_births = 0;
        $birth_day_keys = [];

        foreach ($individuals as $person) {
            $parts = $this->ppdsStatisticsExactDateParts($person['birth'] ?? null, $person['birth_date_text'] ?? '');

            if ($parts === null) {
                continue;
            }

            $exact_births++;
            $key = sprintf('%02d-%02d', $parts[1], $parts[2]);
            $birth_day_keys[$key] = true;

            if (in_array($key, $holidays, true)) {
                $holiday_births++;
            }
        }

        $symmetric = 0;
        $year_events = 0;
        $weekdays = array_fill(0, 7, 0);
        $exact_events = 0;
        $events_by_year = [];
        $month_events = array_fill(1, 12, 0);
        $month_events_by_type = [
            'birth' => array_fill(1, 12, 0),
            'marriage' => array_fill(1, 12, 0),
            'death' => array_fill(1, 12, 0),
        ];

        foreach ($this->ppdsStatisticsAllEvents($individuals, $families) as $event) {
            $date = $event['date'] ?? null;

            if ($date === null || !$date->isOK()) {
                continue;
            }

            $year = $date->gregorianYear();

            if ($year > 0) {
                $year_events++;
                $events_by_year[$year] = ($events_by_year[$year] ?? 0) + 1;

                if (count(array_unique(str_split((string) $year))) <= 2) {
                    $symmetric++;
                }
            }

            $parts = $this->ppdsStatisticsExactDateParts($date, $event['date_text'] ?? '');

            if ($parts === null) {
                continue;
            }

            $exact_events++;
            $month = $parts[1];
            $month_events[$month]++;
            $type = $event['type'] ?? '';

            if (isset($month_events_by_type[$type])) {
                $month_events_by_type[$type][$month]++;
            }

            $weekday = (($date->julianDay() % 7) + 7) % 7;
            $weekdays[$weekday]++;
        }

        $two_centuries = 0;
        $three_centuries = 0;
        $with_years = 0;

        foreach ($individuals as $person) {
            $birth = $person['birth'] ?? null;
            $death = $person['death'] ?? null;

            if ($birth === null || $death === null || !$birth->isOK() || !$death->isOK()) {
                continue;
            }

            $birth_year = $birth->gregorianYear();
            $death_year = $death->gregorianYear();

            if ($birth_year <= 0 || $death_year <= 0) {
                continue;
            }

            $with_years++;

            if (intdiv($birth_year - 1, 100) !== intdiv($death_year - 1, 100)) {
                $two_centuries++;
            }

            if (intdiv($death_year - 1, 100) - intdiv($birth_year - 1, 100) >= 2) {
                $three_centuries++;
            }
        }

        $record_year = null;
        $record_year_total = 0;

        foreach ($events_by_year as $year => $count) {
            if ($count > $record_year_total || ($count === $record_year_total && ($record_year === null || $year < $record_year))) {
                $record_year = $year;
                $record_year_total = $count;
            }
        }

        $month_names = ['Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
        $calm_month = null;
        $calm_total = null;
        $mariage_month = null;
        $mariage_total = 0;
        $death_month = null;
        $death_total = 0;

        for ($month = 1; $month <= 12; $month++) {
            if ($calm_total === null || $month_events[$month] < $calm_total) {
                $calm_month = $month;
                $calm_total = $month_events[$month];
            }

            if ($month_events_by_type['marriage'][$month] > $mariage_total) {
                $mariage_month = $month;
                $mariage_total = $month_events_by_type['marriage'][$month];
            }

            if ($month_events_by_type['death'][$month] > $death_total) {
                $death_month = $month;
                $death_total = $month_events_by_type['death'][$month];
            }
        }

        $days_without_births = 0;

        for ($month = 1; $month <= 12; $month++) {
            for ($day = 1; $day <= 31; $day++) {
                if (!checkdate($month, $day, 2000)) {
                    continue;
                }

                $key = sprintf('%02d-%02d', $month, $day);

                if (!isset($birth_day_keys[$key])) {
                    $days_without_births++;
                }
            }
        }

        $reference_year = $this->ppdsStatisticsSurvivalYear();
        $survival_total = 0;
        $survival_survivors = 0;

        foreach ($individuals as $person) {
            $birth = $person['birth'] ?? null;

            if ($birth === null || !$birth->isOK() || $birth->gregorianYear() <= 0 || $birth->gregorianYear() > $reference_year) {
                continue;
            }

            $birth_year = $birth->gregorianYear();
            $end_year = null;

            foreach (['death', 'burial', 'cremation'] as $type) {
                $event = $person[$type] ?? null;

                if ($event !== null && $event->isOK() && $event->gregorianYear() > 0) {
                    $end_year = $event->gregorianYear();
                    break;
                }
            }

            if ($end_year !== null && ($end_year < $birth_year || $end_year <= $reference_year)) {
                continue;
            }

            $survival_total++;

            if ($end_year === null || $end_year > $reference_year + 20) {
                $survival_survivors++;
            }
        }

        $rows = [
            $this->ppdsStatisticsMetric('Naissances un jour férié', $exact_births === 0 ? null : $holiday_births, 'naissance(s)', $this->ppdsStatisticsDetail($exact_births, 'naissance(s) avec date exacte'), 0),
            $this->ppdsStatisticsMetric('Événements en année répétitive (≤ 2 chiffres distincts)', $year_events === 0 ? null : $symmetric, 'événement(s)', $this->ppdsStatisticsDetail($year_events, 'événement(s) avec année connue'), 0),
        ];
        $day_names = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];

        foreach ($day_names as $index => $day_name) {
            $rows[] = $this->ppdsStatisticsMetric($day_name, $exact_events === 0 ? null : $this->ppdsStatisticsRate($weekdays[$index], $exact_events), '%', $exact_events === 0 ? 'Données insuffisantes' : I18N::number($weekdays[$index]) . ' événement(s)');
        }

        $rows[] = $this->ppdsStatisticsMetric('Personnes ayant vécu sur deux siècles', $with_years === 0 ? null : $this->ppdsStatisticsRate($two_centuries, $with_years), '%', $with_years === 0 ? 'Données insuffisantes' : I18N::number($two_centuries) . ' personne(s) · ' . I18N::number($with_years) . ' fiche(s) avec deux années');
        $rows[] = $this->ppdsStatisticsMetric('Année record d’événements', $record_year === null ? null : (string) $record_year, '', $record_year === null ? 'Données insuffisantes' : I18N::number($record_year_total) . ' événement(s)', 0);
        $rows[] = $this->ppdsStatisticsMetric('Mois le plus calme', $exact_events === 0 ? null : $month_names[$calm_month - 1], '', $exact_events === 0 ? 'Données insuffisantes' : I18N::number($month_events[$calm_month]) . ' événement(s)');
        $rows[] = $this->ppdsStatisticsMetric('Mois avec le plus de mariages', $mariage_total === 0 ? null : $month_names[$mariage_month - 1], '', $mariage_total === 0 ? 'Données insuffisantes' : I18N::number($mariage_total) . ' mariage(s)');
        $rows[] = $this->ppdsStatisticsMetric('Mois avec le plus de décès', $death_total === 0 ? null : $month_names[$death_month - 1], '', $death_total === 0 ? 'Données insuffisantes' : I18N::number($death_total) . ' décès');
        $rows[] = $this->ppdsStatisticsMetric('Personnes ayant vécu sur trois siècles ou plus', $with_years === 0 ? null : $this->ppdsStatisticsRate($three_centuries, $with_years), '%', $with_years === 0 ? 'Données insuffisantes' : I18N::number($three_centuries) . ' personne(s) · ' . I18N::number($with_years) . ' fiche(s) avec deux années');
        $rows[] = $this->ppdsStatisticsMetric('Dates du calendrier sans naissance', $exact_births === 0 ? null : $days_without_births, 'jour(s)', $exact_births === 0 ? 'Données insuffisantes' : I18N::number($exact_births) . ' naissance(s) exacte(s) · 366 dates analysées', 0);
        $rows[] = $this->ppdsStatisticsMetric('Score de survie à ' . ($reference_year + 20) . ' ans', $survival_total === 0 ? null : $this->ppdsStatisticsRate($survival_survivors, $survival_total), '%', $survival_total === 0 ? 'Données insuffisantes' : I18N::number($survival_total) . ' fiche(s) nées au plus tard en ' . $reference_year);

        return $rows;
    }

    private function ppdsStatisticsWeekdayCentury(array $individuals, array $families): array
    {
        $days = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];
        $groups = [];

        foreach ($this->ppdsStatisticsAllEvents($individuals, $families) as $event) {
            $date = $event['date'] ?? null;
            $parts = $this->ppdsStatisticsExactDateParts($date, $event['date_text'] ?? '');

            if ($parts === null || $parts[0] <= 0) {
                continue;
            }

            $century = intdiv($parts[0] - 1, 100) + 1;

            if (!isset($groups[$century])) {
                $groups[$century] = [
                    'label' => $century === 1 ? '1er siècle' : $century . 'e siècle',
                    'cells' => array_fill(0, 7, 0),
                    'total' => 0,
                ];
            }

            $weekday = (($date->julianDay() % 7) + 7) % 7;
            $groups[$century]['cells'][$weekday]++;
            $groups[$century]['total']++;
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
                'total' => $group['total'],
            ];
        }

        return ['days' => $days, 'rows' => $rows];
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

    private function ppdsStatisticsDistance(float $latitude1, float $longitude1, float $latitude2, float $longitude2): float
    {
        $latitude_delta = deg2rad($latitude2 - $latitude1);
        $longitude_delta = deg2rad($longitude2 - $longitude1);
        $latitude1 = deg2rad($latitude1);
        $latitude2 = deg2rad($latitude2);
        $a = sin($latitude_delta / 2) ** 2
            + cos($latitude1) * cos($latitude2) * sin($longitude_delta / 2) ** 2;
        $a = max(0, min(1, $a));

        return 2 * 6371 * asin(sqrt($a));
    }

    private function ppdsStatisticsMobility(array $individuals, array $families): array
    {
        $gps_events = [];

        foreach ($this->ppdsStatisticsAllEvents($individuals, $families) as $event) {
            if (isset($event['latitude'], $event['longitude']) && is_numeric($event['latitude']) && is_numeric($event['longitude'])) {
                $gps_events[] = $event;
            }
        }

        $center = null;
        $center_detail = 'Données insuffisantes';

        if ($gps_events !== []) {
            $latitude_sum = 0.0;
            $longitude_sum = 0.0;

            foreach ($gps_events as $event) {
                $latitude_sum += (float) $event['latitude'];
                $longitude_sum += (float) $event['longitude'];
            }

            $center = I18N::number($latitude_sum / count($gps_events), 4) . ' · ' . I18N::number($longitude_sum / count($gps_events), 4);
            $center_detail = I18N::number(count($gps_events)) . ' événement(s) géolocalisé(s)';
        }

        $spouse_distances = [];

        foreach ($families as $family) {
            $spouses = $this->ppdsStatisticsFamilySpouses($family, $individuals);

            if (count($spouses) !== 2) {
                continue;
            }

            $positions = [];

            foreach ($spouses as $spouse) {
                $positions[] = isset($spouse['birth_latitude'], $spouse['birth_longitude'])
                    ? [(float) $spouse['birth_latitude'], (float) $spouse['birth_longitude']]
                    : null;
            }

            if ($positions[0] !== null && $positions[1] !== null) {
                $spouse_distances[] = $this->ppdsStatisticsDistance($positions[0][0], $positions[0][1], $positions[1][0], $positions[1][1]);
            }
        }

        $migrated = 0;
        $with_places = 0;

        foreach ($individuals as $person) {
            $birth_parts = $this->ppdsStatisticsPlaceParts($person['birth_place'] ?? '');
            $death_parts = $this->ppdsStatisticsPlaceParts($person['death_place'] ?? '');
            $birth_commune = trim($birth_parts[0] ?? '');
            $death_commune = trim($death_parts[0] ?? '');

            if ($birth_commune === '' || $death_commune === '') {
                continue;
            }

            $with_places++;

            if ($this->ppdsStatisticsNormalizePlace($birth_commune) !== $this->ppdsStatisticsNormalizePlace($death_commune)) {
                $migrated++;
            }
        }

        $events_by_person = array_fill_keys(array_keys($individuals), []);

        foreach ($individuals as $person) {
            foreach (['birth', 'death'] as $type) {
                foreach ($this->ppdsStatisticsPersonEvents($person, $type) as $event) {
                    $events_by_person[$person['xref']][] = $event;
                }
            }
        }

        foreach ($families as $family) {
            foreach (['husband', 'wife'] as $key) {
                $xref = $family[$key];

                if ($xref === null || !isset($events_by_person[$xref])) {
                    continue;
                }

                foreach ($this->ppdsStatisticsFamilyEvents($family) as $event) {
                    $events_by_person[$xref][] = $event;
                }
            }
        }

        $people_with_communes = 0;
        $people_with_multiple_communes = 0;
        $maximum_communes = 0;

        foreach ($events_by_person as $events) {
            $communes = [];

            foreach ($events as $event) {
                $parts = $this->ppdsStatisticsPlaceParts($event['place'] ?? '');
                $commune = trim($parts[0] ?? '');
                $key = $this->ppdsStatisticsNormalizePlace($commune);

                if ($key !== '') {
                    $communes[$key] = true;
                }
            }

            if ($communes !== []) {
                $people_with_communes++;
            }

            if (count($communes) >= 2) {
                $people_with_multiple_communes++;
            }

            $maximum_communes = max($maximum_communes, count($communes));
        }

        $generations = $this->ppdsStatisticsGenerationMap($individuals, $families);
        $parent_child_distances = [];
        $parent_child_by_generation = [];
        $seen_parent_child_gps = [];

        foreach ($families as $family) {
            $children = $this->ppdsStatisticsFamilyChildren($family, $individuals);
            $spouses = $this->ppdsStatisticsFamilySpouses($family, $individuals);

            foreach ($children as $child) {
                if (!isset($child['birth_latitude'], $child['birth_longitude']) || !is_numeric($child['birth_latitude']) || !is_numeric($child['birth_longitude'])) {
                    continue;
                }

                foreach ($spouses as $parent) {
                    $key = $parent['xref'] . '|' . $child['xref'];

                    if (isset($seen_parent_child_gps[$key])) {
                        continue;
                    }

                    $seen_parent_child_gps[$key] = true;

                    if (!isset($parent['birth_latitude'], $parent['birth_longitude']) || !is_numeric($parent['birth_latitude']) || !is_numeric($parent['birth_longitude'])) {
                        continue;
                    }

                    $distance = $this->ppdsStatisticsDistance(
                        (float) $parent['birth_latitude'],
                        (float) $parent['birth_longitude'],
                        (float) $child['birth_latitude'],
                        (float) $child['birth_longitude']
                    );
                    $parent_child_distances[] = $distance;
                    $generation = $generations[$parent['xref']] ?? 1;
                    $parent_child_by_generation[$generation][] = $distance;
                }
            }
        }

        $maximum_distance = 0.0;
        $people_with_moves = 0;

        foreach ($events_by_person as $events) {
            $positions = [];

            foreach ($events as $event) {
                if (isset($event['latitude'], $event['longitude']) && is_numeric($event['latitude']) && is_numeric($event['longitude'])) {
                    $positions[] = [(float) $event['latitude'], (float) $event['longitude']];
                }
            }

            if (count($positions) < 2) {
                continue;
            }

            $person_maximum = 0.0;

            for ($i = 0, $count = count($positions); $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $person_maximum = max($person_maximum, $this->ppdsStatisticsDistance($positions[$i][0], $positions[$i][1], $positions[$j][0], $positions[$j][1]));
                }
            }

            if ($person_maximum > 0) {
                $people_with_moves++;
                $maximum_distance = max($maximum_distance, $person_maximum);
            }
        }

        $rows = [
            $this->ppdsStatisticsMetric('Plus grand déménagement entre deux événements', $people_with_moves === 0 ? null : $maximum_distance, 'km', $this->ppdsStatisticsDetail($people_with_moves, 'personne(s) avec plusieurs positions')),
            $this->ppdsStatisticsMetric('Distance moyenne entre les lieux de naissance des époux', $spouse_distances === [] ? null : array_sum($spouse_distances) / count($spouse_distances), 'km', $this->ppdsStatisticsDetail(count($spouse_distances), 'couple(s) avec positions')),
            $this->ppdsStatisticsMetric('Plus grand écart de distance entre les lieux de naissance des époux', $spouse_distances === [] ? null : max($spouse_distances), 'km', $this->ppdsStatisticsDetail(count($spouse_distances), 'couple(s) avec positions')),
            $this->ppdsStatisticsMetric('Taux de migration entre communes', $with_places === 0 ? null : $this->ppdsStatisticsRate($migrated, $with_places), '%', $this->ppdsStatisticsDetail($with_places, 'fiche(s) avec lieux de naissance et de décès')),
            $this->ppdsStatisticsMetric('Centre géographique de la famille', $center, '', $center_detail, 4),
            $this->ppdsStatisticsMetric('Nombre maximal de communes visitées', $maximum_communes === 0 ? null : $maximum_communes, 'commune(s)', $people_with_communes === 0 ? 'Données insuffisantes' : I18N::number($people_with_multiple_communes) . ' personne(s) avec plusieurs communes · ' . I18N::number($people_with_communes) . ' fiche(s) avec lieu', 0),
            $this->ppdsStatisticsMetric('Distance GPS maximale parent-enfant', $parent_child_distances === [] ? null : max($parent_child_distances), 'km', $this->ppdsStatisticsDetail(count($parent_child_distances), 'lien(s) parent-enfant avec GPS')),
        ];

        ksort($parent_child_by_generation);

        foreach ($parent_child_by_generation as $generation => $distances) {
            $rows[] = $this->ppdsStatisticsMetric('Distance GPS moyenne parent-enfant — génération ' . $generation, array_sum($distances) / count($distances), 'km', $this->ppdsStatisticsDetail(count($distances), 'lien(s) parent-enfant avec GPS'));
        }

        return $rows;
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
            'civil_source' => (bool) ($person[$type . '_civil_source'] ?? false),
            'gps' => (bool) ($person[$type . '_gps'] ?? false),
            'latitude' => $person[$type . '_latitude'] ?? null,
            'longitude' => $person[$type . '_longitude'] ?? null,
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
            'civil_source' => (bool) ($family['marriage_civil_source'] ?? false),
            'gps' => (bool) ($family['marriage_gps'] ?? false),
            'latitude' => $family['marriage_latitude'] ?? null,
            'longitude' => $family['marriage_longitude'] ?? null,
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

    private function ppdsStatisticsDetail(int $count, string $label): string
    {
        return $count > 0 ? I18N::number($count) . ' ' . $label : 'Données insuffisantes';
    }

    private function ppdsStatisticsMetric(string $label, string|int|float|null $value, string $unit, string $detail, int $decimals = 1): array
    {
        if ($value === null) {
            $display = '—';
        } elseif (is_string($value)) {
            $display = $value;
        } else {
            $display = I18N::number($value, $decimals) . ($unit === '' ? '' : ' ' . $unit);
        }

        return ['label' => $label, 'value' => $display, 'detail' => $detail];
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

    private function ppdsStatisticsGenerationRecords(array $individuals, array $families): array
    {
        $generations = $this->ppdsStatisticsGenerationMap($individuals, $families);
        $birth_days = [];

        foreach ($individuals as $person) {
            $day = $this->ppdsStatisticsExactDay($person['birth'] ?? null);

            if ($day === null) {
                continue;
            }

            $generation = $generations[$person['xref']] ?? 1;
            $birth_days[$generation][] = $day;
        }

        $maximum_gap = 0.0;
        $gap_generation = null;
        $gap_count = 0;

        foreach ($birth_days as $generation => $days) {
            if (count($days) < 2) {
                continue;
            }

            $gap = (max($days) - min($days)) / 365.25;

            if ($gap_generation === null || $gap > $maximum_gap) {
                $maximum_gap = $gap;
                $gap_generation = $generation;
                $gap_count = count($days);
            }
        }

        $relations = $this->ppdsStatisticsRelations($individuals, $families);
        $intervals = [];

        foreach ($relations['children'] as $parent_xref => $children) {
            if (!isset($individuals[$parent_xref])) {
                continue;
            }

            $parent_day = $this->ppdsStatisticsExactDay($individuals[$parent_xref]['birth'] ?? null);

            if ($parent_day === null) {
                continue;
            }

            foreach (array_keys($children) as $child_xref) {
                if (!isset($individuals[$child_xref])) {
                    continue;
                }

                $child_day = $this->ppdsStatisticsExactDay($individuals[$child_xref]['birth'] ?? null);

                if ($child_day === null) {
                    continue;
                }

                $age = ($child_day - $parent_day) / 365.25;

                if ($age >= 15 && $age <= 70) {
                    $intervals[] = $age;
                }
            }
        }

        $events = [];
        $current_year = (int) date('Y');

        foreach ($individuals as $person) {
            $birth = $person['birth'] ?? null;

            if ($birth === null || !$birth->isOK() || $birth->gregorianYear() <= 0) {
                continue;
            }

            $birth_year = $birth->gregorianYear();
            $end_year = null;

            foreach (['death', 'burial', 'cremation'] as $type) {
                $event = $person[$type] ?? null;

                if ($event !== null && $event->isOK() && $event->gregorianYear() > 0) {
                    $end_year = $event->gregorianYear();
                    break;
                }
            }

            $end_year ??= $current_year;

            if ($end_year < $birth_year) {
                continue;
            }

            $generation = $generations[$person['xref']] ?? 1;
            $events[$birth_year][] = [$generation, 1];
            $events[$end_year + 1][] = [$generation, -1];
        }

        ksort($events);
        $active = [];
        $active_total = 0;
        $maximum_simultaneous = 0;
        $record_year = null;
        $record_total = 0;

        foreach ($events as $year => $changes) {
            foreach ($changes as [$generation, $delta]) {
                $active_total += $delta;
                $active[$generation] = ($active[$generation] ?? 0) + $delta;

                if ($active[$generation] <= 0) {
                    unset($active[$generation]);
                }
            }

            $simultaneous = count($active);

            if ($simultaneous > $maximum_simultaneous) {
                $maximum_simultaneous = $simultaneous;
                $record_year = $year;
                $record_total = $active_total;
            }
        }

        $interval_detail = $intervals === []
            ? 'Données insuffisantes'
            : I18N::number(count($intervals)) . ' intervalle(s) analysé(s)';

        return [
            $this->ppdsStatisticsMetric('Fossé générationnel maximal', $gap_generation === null ? null : $maximum_gap, 'ans', $gap_generation === null ? 'Données insuffisantes' : 'Génération ' . $gap_generation . ' · ' . I18N::number($gap_count) . ' fiche(s) avec date exacte'),
            $this->ppdsStatisticsMetric('Intervalle moyen entre deux générations', $intervals === [] ? null : array_sum($intervals) / count($intervals), 'ans', $interval_detail),
            $this->ppdsStatisticsMetric('Plus court intervalle entre deux générations', $intervals === [] ? null : min($intervals), 'ans', $interval_detail),
            $this->ppdsStatisticsMetric('Plus long intervalle entre deux générations', $intervals === [] ? null : max($intervals), 'ans', $interval_detail),
            $this->ppdsStatisticsMetric('Record de générations vivantes simultanément', $maximum_simultaneous === 0 ? null : $maximum_simultaneous, 'génération(s)', $record_year === null ? 'Données insuffisantes' : 'Année ' . $record_year . ' · ' . I18N::number($record_total) . ' personne(s) vivante(s)', 0),
        ];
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

    private function ppdsStatisticsFamilyRecords(array $individuals, array $families): array
    {
        $spouse_gaps = [];
        $parent_ages = [];
        $largest_siblings = 0;
        $families_with_children = 0;
        $multiple_families = 0;
        $multiple_eligible = 0;
        $widowhoods = [];
        $three_child_families = 0;
        $sibling_lifespan_sums = [];
        $mirror_families = 0;
        $mirror_eligible = 0;
        $death_age_counts = [];
        $round_ages = 0;
        $exact_death_ages = 0;
        $seen_parent_child = [];

        foreach ($families as $family) {
            $spouses = $this->ppdsStatisticsFamilySpouses($family, $individuals);
            $spouse_days = [];

            foreach ($spouses as $spouse) {
                $day = $this->ppdsStatisticsExactDay($spouse['birth'] ?? null);

                if ($day !== null) {
                    $spouse_days[] = $day;
                }
            }

            if (count($spouse_days) === 2) {
                $spouse_gaps[] = (max($spouse_days) - min($spouse_days)) / 365.25;
            }

            $deaths = [];

            foreach ($spouses as $spouse) {
                $death = $spouse['death'] ?? null;

                if ($death !== null && $death->isOK()) {
                    $deaths[] = $death->julianDay();
                }
            }

            if (count($deaths) === 2) {
                $widowhoods[] = abs($deaths[0] - $deaths[1]) / 365.25;
            }

            $children = $this->ppdsStatisticsFamilyChildren($family, $individuals);

            if ($children !== []) {
                $families_with_children++;
                $largest_siblings = max($largest_siblings, count($children));

                if (count($children) === 3) {
                    $three_child_families++;
                }
            }

            $family_lifespans = [];

            foreach ($children as $child) {
                $age = $this->ppdsStatisticsAge($child['birth'] ?? null, $child['death'] ?? null);

                if ($age === null || $age > 120) {
                    $family_lifespans = [];
                    break;
                }

                $family_lifespans[] = $age;
            }

            if ($children !== [] && count($family_lifespans) === count($children)) {
                $sibling_lifespan_sums[] = array_sum($family_lifespans);
            }

            if (count($children) >= 3) {
                $ordered_children = [];
                $eligible = true;

                foreach ($children as $child) {
                    $day = $this->ppdsStatisticsExactDay($child['birth'] ?? null);
                    $given = trim((string) ($child['given'] ?? ''));
                    $sex = strtoupper((string) ($child['sex'] ?? 'U'));

                    if ($given === '' || !in_array($sex, ['M', 'F'], true)) {
                        $eligible = false;
                        break;
                    }

                    $ordered_children[] = [
                        'day' => $day,
                        'sex' => $sex,
                        'initial' => $this->ppdsStatisticsFirstLetter($given),
                    ];
                }

                if ($eligible) {
                    $mirror_eligible++;
                    $initials = array_unique(array_column($ordered_children, 'initial'));
                    $same_initial = count($initials) === 1;
                    $alternating = true;
                    $has_all_days = true;

                    foreach ($ordered_children as $child) {
                        if ($child['day'] === null) {
                            $has_all_days = false;
                            break;
                        }
                    }

                    if ($has_all_days) {
                        usort($ordered_children, static fn (array $a, array $b): int => $a['day'] <=> $b['day']);

                        for ($i = 1, $count = count($ordered_children); $i < $count; $i++) {
                            if ($ordered_children[$i]['sex'] === $ordered_children[$i - 1]['sex']) {
                                $alternating = false;
                                break;
                            }
                        }
                    } else {
                        $alternating = false;
                    }

                    if ($same_initial || $alternating) {
                        $mirror_families++;
                    }
                }
            }

            $child_days = [];

            foreach ($children as $child) {
                $day = $this->ppdsStatisticsExactDay($child['birth'] ?? null);

                if ($day !== null) {
                    $child_days[] = $day;
                }
            }

            if (count($child_days) >= 2) {
                $multiple_eligible++;
                sort($child_days);

                for ($i = 1, $count = count($child_days); $i < $count; $i++) {
                    if ($child_days[$i] - $child_days[$i - 1] <= 7) {
                        $multiple_families++;
                        break;
                    }
                }
            }

            foreach ($children as $child) {
                foreach ($spouses as $parent) {
                    $key = $parent['xref'] . '|' . $child['xref'];

                    if (isset($seen_parent_child[$key])) {
                        continue;
                    }

                    $seen_parent_child[$key] = true;
                    $age = $this->ppdsStatisticsExactAge($parent['birth'] ?? null, $child['birth'] ?? null);

                    if ($age !== null && $age >= 15 && $age <= 80) {
                        $parent_ages[] = $age;
                    }
                }
            }
        }

        $lifespans = [];

        foreach ($individuals as $person) {
            $age = $this->ppdsStatisticsAge($person['birth'] ?? null, $person['death'] ?? null);

            if ($age !== null && $age <= 120) {
                $lifespans[] = $age;
            }
        }

        foreach ($individuals as $person) {
            $birth_parts = $this->ppdsStatisticsExactDateParts($person['birth'] ?? null, $person['birth_date_text'] ?? '');
            $death_parts = $this->ppdsStatisticsExactDateParts($person['death'] ?? null, $person['death_date_text'] ?? '');

            if ($birth_parts === null || $death_parts === null) {
                continue;
            }

            [$birth_year, $birth_month, $birth_day] = $birth_parts;
            [$death_year, $death_month, $death_day] = $death_parts;
            $age = $death_year - $birth_year;

            if ($death_month < $birth_month || ($death_month === $birth_month && $death_day < $birth_day)) {
                $age--;
            }

            if ($age < 0 || $age > 120) {
                continue;
            }

            $exact_death_ages++;
            $death_age_counts[$age] = ($death_age_counts[$age] ?? 0) + 1;

            if ($death_month === $birth_month && $death_day === $birth_day && $age >= 10 && $age % 10 === 0) {
                $round_ages++;
            }
        }

        $mode_age = null;
        $mode_count = 0;

        foreach ($death_age_counts as $age => $count) {
            if ($mode_age === null || $count > $mode_count || ($count === $mode_count && $age < $mode_age)) {
                $mode_age = $age;
                $mode_count = $count;
            }
        }

        return [
            $this->ppdsStatisticsMetric('Écart d’âge maximal entre époux', $spouse_gaps === [] ? null : max($spouse_gaps), 'ans', $this->ppdsStatisticsDetail(count($spouse_gaps), 'couple(s) avec dates exactes')),
            $this->ppdsStatisticsMetric('Plus jeune parent à la naissance', $parent_ages === [] ? null : min($parent_ages), 'ans', $this->ppdsStatisticsDetail(count($parent_ages), 'calcul(s)')),
            $this->ppdsStatisticsMetric('Plus vieux parent à la naissance', $parent_ages === [] ? null : max($parent_ages), 'ans', $this->ppdsStatisticsDetail(count($parent_ages), 'calcul(s)')),
            $this->ppdsStatisticsMetric('Fratrie la plus nombreuse', $largest_siblings > 0 ? $largest_siblings : null, 'enfant(s)', $this->ppdsStatisticsDetail($families_with_children, 'famille(s) avec enfants'), 0),
            $this->ppdsStatisticsMetric('Record d’âge au décès', $lifespans === [] ? null : max($lifespans), 'ans', $this->ppdsStatisticsDetail(count($lifespans), 'durée(s) de vie')),
            $this->ppdsStatisticsMetric('Naissances multiples détectables (≤ 7 jours)', $multiple_eligible === 0 ? null : $multiple_families, 'famille(s)', $multiple_eligible > 0 ? I18N::number($multiple_eligible) . ' famille(s) analysée(s)' : 'Données insuffisantes', 0),
            $this->ppdsStatisticsMetric('Record de veuvage', $widowhoods === [] ? null : max($widowhoods), 'ans', $this->ppdsStatisticsDetail(count($widowhoods), 'couple(s) avec deux dates de décès')),
            $this->ppdsStatisticsMetric('Familles avec exactement 3 enfants', $families_with_children === 0 ? null : $three_child_families, 'famille(s)', $this->ppdsStatisticsDetail($families_with_children, 'famille(s) avec enfants'), 0),
            $this->ppdsStatisticsMetric('Cumul des années vécues par une fratrie', $sibling_lifespan_sums === [] ? null : max($sibling_lifespan_sums), 'ans', $this->ppdsStatisticsDetail(count($sibling_lifespan_sums), 'fratrie(s) avec dates complètes')),
            $this->ppdsStatisticsMetric('Fratries en miroir (initiale ou alternance)', $mirror_eligible === 0 ? null : $mirror_families, 'famille(s)', $mirror_eligible === 0 ? 'Données insuffisantes' : I18N::number($mirror_eligible) . ' fratrie(s) analysée(s)', 0),
            $this->ppdsStatisticsMetric('Âge au décès le plus fréquent', $mode_age, 'ans', $exact_death_ages === 0 ? 'Données insuffisantes' : I18N::number($mode_count) . ' décès à cet âge · ' . I18N::number($exact_death_ages) . ' fiche(s) avec dates exactes', 0),
            $this->ppdsStatisticsMetric('Décès à un âge rond (multiple de 10)', $exact_death_ages === 0 ? null : $round_ages, 'personne(s)', $exact_death_ages === 0 ? 'Données insuffisantes' : I18N::number($exact_death_ages) . ' fiche(s) avec dates exactes', 0),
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

    private function ppdsStatisticsTextLength(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value);
        }

        return preg_match_all('/./u', $value, $matches) ?: strlen($value);
    }

    private function ppdsStatisticsNameKey(string $name): string
    {
        $name = $this->ppdsStatisticsNormalizeName($name);

        $name = str_replace(
            ['À', 'Â', 'Ä', 'Á', 'Ã', 'Å', 'Ç', 'È', 'É', 'Ê', 'Ë', 'Ì', 'Í', 'Î', 'Ï', 'Ñ', 'Ò', 'Ó', 'Ô', 'Ö', 'Õ', 'Ù', 'Ú', 'Û', 'Ü', 'Ý', 'Ÿ', 'Œ', 'Æ', 'à', 'â', 'ä', 'á', 'ã', 'å', 'ç', 'è', 'é', 'ê', 'ë', 'ì', 'í', 'î', 'ï', 'ñ', 'ò', 'ó', 'ô', 'ö', 'õ', 'ù', 'ú', 'û', 'ü', 'ý', 'ÿ', 'œ', 'æ'],
            ['A', 'A', 'A', 'A', 'A', 'A', 'C', 'E', 'E', 'E', 'E', 'I', 'I', 'I', 'I', 'N', 'O', 'O', 'O', 'O', 'O', 'U', 'U', 'U', 'U', 'Y', 'Y', 'OE', 'AE', 'a', 'a', 'a', 'a', 'a', 'a', 'c', 'e', 'e', 'e', 'e', 'i', 'i', 'i', 'i', 'n', 'o', 'o', 'o', 'o', 'o', 'u', 'u', 'u', 'u', 'y', 'y', 'oe', 'ae'],
            $name
        );

        return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $name));
    }

    private function ppdsStatisticsFirstLetter(string $value): string
    {
        if (preg_match('/^./u', trim($value), $match) !== 1) {
            return '';
        }

        return function_exists('mb_strtoupper') ? mb_strtoupper($match[0]) : strtoupper($match[0]);
    }

    private function ppdsStatisticsNameRecords(array $individuals, array $families): array
    {
        $given_counts = [];
        $given_labels = [];
        $surname_groups = [];
        $initial_counts = [];
        $named = 0;

        foreach ($individuals as $person) {
            $given = trim($person['given'] ?? '');
            $surname = trim($person['surname'] ?? '');

            if ($given !== '') {
                $named++;
                $key = $this->ppdsStatisticsNormalizeName($given);
                $given_counts[$key] = ($given_counts[$key] ?? 0) + 1;
                $given_labels[$key] ??= $given;
                $initial = $this->ppdsStatisticsFirstLetter($given);

                if ($initial !== '') {
                    $initial_counts[$initial] = ($initial_counts[$initial] ?? 0) + 1;
                }
            }

            if ($surname !== '') {
                $key = $this->ppdsStatisticsNameKey($surname);

                if ($key === '') {
                    continue;
                }

                $surname_groups[$key]['total'] = ($surname_groups[$key]['total'] ?? 0) + 1;
                $surname_groups[$key]['labels'][$surname] = ($surname_groups[$key]['labels'][$surname] ?? 0) + 1;
            }
        }

        $rarest_label = null;
        $rarest_count = 0;
        $longest_label = null;
        $longest_length = 0;

        foreach ($given_counts as $key => $count) {
            $label = $given_labels[$key];

            if ($rarest_label === null || $count < $rarest_count || ($count === $rarest_count && strcasecmp($label, $rarest_label) < 0)) {
                $rarest_label = $label;
                $rarest_count = $count;
            }

            $length = $this->ppdsStatisticsTextLength($label);

            if ($longest_label === null || $length > $longest_length) {
                $longest_label = $label;
                $longest_length = $length;
            }
        }

        $best_variants = null;
        $best_variant_total = 0;

        foreach ($surname_groups as $group) {
            if (count($group['labels']) < 2) {
                continue;
            }

            $variants = [];

            foreach ($group['labels'] as $label => $count) {
                $variants[] = ['label' => $label, 'value' => $count];
            }

            usort($variants, static fn (array $a, array $b): int => $b['value'] <=> $a['value'] ?: strcmp($a['label'], $b['label']));

            if ($best_variants === null || count($variants) > count($best_variants)) {
                $best_variants = $variants;
                $best_variant_total = $group['total'];
            }
        }

        $relations = $this->ppdsStatisticsRelations($individuals, $families);
        $transmission_total = 0;
        $transmission_matches = 0;

        foreach ($individuals as $person) {
            $given_key = $this->ppdsStatisticsNormalizeName($person['given'] ?? '');
            $parent_xrefs = array_keys($relations['parents'][$person['xref']] ?? []);

            if ($given_key === '' || $parent_xrefs === []) {
                continue;
            }

            $relative_xrefs = $parent_xrefs;

            foreach ($parent_xrefs as $parent_xref) {
                foreach (array_keys($relations['parents'][$parent_xref] ?? []) as $grandparent_xref) {
                    $relative_xrefs[] = $grandparent_xref;
                }
            }

            $transmission_total++;

            foreach (array_unique($relative_xrefs) as $relative_xref) {
                if ($this->ppdsStatisticsNormalizeName($individuals[$relative_xref]['given'] ?? '') === $given_key) {
                    $transmission_matches++;
                    break;
                }
            }
        }

        uasort($initial_counts, static fn (int $a, int $b): int => $b <=> $a);
        $initial_text = [];

        foreach (array_slice($initial_counts, 0, 3, true) as $initial => $count) {
            $initial_text[] = $initial . ' (' . I18N::number($count) . ')';
        }

        $variant_value = $best_variants === null ? null : implode(' / ', array_slice(array_column($best_variants, 'label'), 0, 3));
        $variant_detail = $best_variants === null
            ? 'Données insuffisantes'
            : I18N::number(count($best_variants)) . ' graphie(s) · ' . I18N::number($best_variant_total) . ' fiche(s)';

        $generations = $this->ppdsStatisticsGenerationMap($individuals, $families);
        $century_names = [];
        $name_generations = [];
        $palindromes = 0;
        $anagram_groups = [];

        foreach ($individuals as $person) {
            $given = trim((string) ($person['given'] ?? ''));
            $key = $this->ppdsStatisticsNameKey($given);

            if ($given === '' || $key === '') {
                continue;
            }

            $birth = $person['birth'] ?? null;

            if ($birth !== null && $birth->isOK() && $birth->gregorianYear() > 0) {
                $century = intdiv($birth->gregorianYear() - 1, 100) + 1;
                $century_names[$century]['total'] = ($century_names[$century]['total'] ?? 0) + 1;
                $century_names[$century]['names'][$key]['label'] ??= $given;
                $century_names[$century]['names'][$key]['count'] = ($century_names[$century]['names'][$key]['count'] ?? 0) + 1;
            }

            $generation = $generations[$person['xref']] ?? 1;
            $name_generations[$key][$generation] = true;

            if (strlen($key) >= 3 && $key === strrev($key)) {
                $palindromes++;
            }

            $letters = str_split($key);
            sort($letters);
            $anagram_groups[implode('', $letters)][$key] = true;
        }

        $shared_names = 0;

        foreach ($name_generations as $name_generation_set) {
            if (count($name_generation_set) >= 2) {
                $shared_names++;
            }
        }

        $anagram_count = 0;
        $anagram_names = 0;

        foreach ($anagram_groups as $names) {
            if (count($names) >= 2) {
                $anagram_count++;
                $anagram_names += count($names);
            }
        }

        $rows = [
            $this->ppdsStatisticsMetric('Prénom le plus rare', $rarest_label, '', $rarest_label === null ? 'Données insuffisantes' : $this->ppdsStatisticsDetail($rarest_count, 'occurrence(s)'), 0),
            $this->ppdsStatisticsMetric('Prénom le plus long', $longest_label === null ? null : $longest_label . ' (' . $longest_length . ' lettre(s))', '', $this->ppdsStatisticsDetail($named, 'prénom(s) analysé(s)'), 0),
            $this->ppdsStatisticsMetric('Variantes orthographiques d’un nom', $variant_value, '', $variant_detail, 0),
            $this->ppdsStatisticsMetric('Transmission du prénom parental ou grand-parental', $transmission_total === 0 ? null : $this->ppdsStatisticsRate($transmission_matches, $transmission_total), '%', $this->ppdsStatisticsDetail($transmission_total, 'enfant(s) avec parents connus')),
            $this->ppdsStatisticsMetric('Initiales les plus fréquentes', $initial_text === [] ? null : implode(' · ', $initial_text), '', $this->ppdsStatisticsDetail($named, 'prénom(s) analysé(s)'), 0),
            $this->ppdsStatisticsMetric('Prénoms présents sur plusieurs générations', $named === 0 ? null : $shared_names, 'prénom(s)', $named === 0 ? 'Données insuffisantes' : I18N::number(count($name_generations)) . ' prénom(s) distinct(s) analysé(s)', 0),
            $this->ppdsStatisticsMetric('Prénoms palindromes', $named === 0 ? null : $palindromes, 'personne(s)', $this->ppdsStatisticsDetail($named, 'prénom(s) analysé(s)'), 0),
            $this->ppdsStatisticsMetric('Groupes de prénoms anagrammes', $named === 0 ? null : $anagram_count, 'groupe(s)', $named === 0 ? 'Données insuffisantes' : I18N::number($anagram_names) . ' prénom(s) distinct(s) concerné(s)', 0),
        ];

        ksort($century_names);

        foreach ($century_names as $century => $group) {
            if ($group['total'] < 2) {
                continue;
            }

            $century_rare_label = null;
            $century_rare_count = 0;

            foreach ($group['names'] as $name) {
                if ($century_rare_label === null || $name['count'] < $century_rare_count || ($name['count'] === $century_rare_count && strcasecmp($name['label'], $century_rare_label) < 0)) {
                    $century_rare_label = $name['label'];
                    $century_rare_count = $name['count'];
                }
            }

            $rows[] = $this->ppdsStatisticsMetric(
                'Prénom le plus rare — ' . ($century === 1 ? '1er siècle' : $century . 'e siècle'),
                $century_rare_label,
                '',
                I18N::number($century_rare_count) . ' occurrence(s) · ' . I18N::number($group['total']) . ' prénom(s) analysé(s)',
                0
            );
        }

        return $rows;
    }

    private function ppdsStatisticsProfessions(array $individuals): array
    {
        $counts = [];
        $labels = [];

        foreach ($individuals as $person) {
            $occupation = trim((string) preg_replace('/\s+/u', ' ', $person['occupation'] ?? ''));

            if ($occupation === '') {
                continue;
            }

            $key = function_exists('mb_strtolower') ? mb_strtolower($occupation) : strtolower($occupation);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $labels[$key] ??= $occupation;
        }

        $rows = [];

        foreach ($counts as $key => $count) {
            $rows[] = ['label' => $labels[$key], 'count' => $count];
        }

        usort($rows, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']));
        $total = array_sum($counts);
        $common = $rows[0] ?? null;
        $rare = count($rows) > 1 ? $rows[count($rows) - 1] : null;
        $common_detail = $common === null
            ? 'Données insuffisantes'
            : I18N::number($common['count']) . ' personne(s) · ' . I18N::number($this->ppdsStatisticsRate($common['count'], $total), 1) . ' %';
        $rare_detail = $rare === null
            ? (count($rows) === 1 ? 'Aucune profession rare distincte' : 'Données insuffisantes')
            : I18N::number($rare['count']) . ' personne(s)';

        return [
            $this->ppdsStatisticsMetric('Profession la plus courante', $common['label'] ?? null, '', $common_detail),
            $this->ppdsStatisticsMetric('Profession la plus rare', $rare['label'] ?? null, '', $rare_detail),
        ];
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

    private function ppdsStatisticsActsSources(array $individuals, array $families): array
    {
        $marriage_civil = array_fill_keys(array_keys($individuals), false);
        $marriage_exact = array_fill_keys(array_keys($individuals), false);

        foreach ($families as $family) {
            $civil = !empty($family['marriage_civil_source']);
            $exact = $this->ppdsStatisticsExactDay($family['marriage'] ?? null) !== null;

            foreach (['husband', 'wife'] as $key) {
                $xref = $family[$key];

                if ($xref !== null && isset($individuals[$xref])) {
                    $marriage_civil[$xref] = $marriage_civil[$xref] || $civil;
                    $marriage_exact[$xref] = $marriage_exact[$xref] || $exact;
                }
            }
        }

        $trio = 0;
        $exact_dates = 0;

        foreach ($individuals as $person) {
            $xref = $person['xref'];

            if (!empty($person['birth_civil_source']) && !empty($person['death_civil_source']) && !empty($marriage_civil[$xref])) {
                $trio++;
            }

            $has_exact_date = $this->ppdsStatisticsExactDay($person['birth'] ?? null) !== null
                || $this->ppdsStatisticsExactDay($person['death'] ?? null) !== null
                || !empty($marriage_exact[$xref]);

            if ($has_exact_date) {
                $exact_dates++;
            }
        }

        $witness_counts = [];
        $witness_labels = [];
        $witness_total = 0;

        foreach (array_merge(array_values($individuals), array_values($families)) as $record) {
            foreach ($record['witnesses'] ?? [] as $name) {
                $key = $this->ppdsStatisticsNormalizeName($name);

                if ($key === '') {
                    continue;
                }

                $witness_total++;
                $witness_counts[$key] = ($witness_counts[$key] ?? 0) + 1;
                $witness_labels[$key] ??= $name;
            }
        }

        $recurring = [];

        foreach ($witness_counts as $key => $count) {
            if ($count > 1) {
                $recurring[$key] = $count;
            }
        }

        uasort($recurring, static fn (int $a, int $b): int => $b <=> $a);
        $include_names = Auth::check() && $this->ppdsStatisticsVisibility('acts_sources') === 'members';
        $recurring_labels = [];

        foreach (array_slice($recurring, 0, 3, true) as $key => $count) {
            $recurring_labels[] = $witness_labels[$key];
        }

        $witness_value = null;
        $witness_unit = 'nom(s)';

        if ($witness_total > 0) {
            if ($include_names && $recurring_labels !== []) {
                $witness_value = implode(' · ', $recurring_labels);
                $witness_unit = '';
            } else {
                $witness_value = count($recurring);
            }
        }

        $witness_detail = $witness_total === 0
            ? 'Données insuffisantes'
            : I18N::number(count($recurring)) . ' nom(s) récurrent(s) · ' . I18N::number($witness_total) . ' occurrence(s) analysée(s)';
        $total = count($individuals);

        return [
            $this->ppdsStatisticsMetric('Trio de sources : naissance, mariage et décès', $total === 0 ? null : $this->ppdsStatisticsRate($trio, $total), '%', $total === 0 ? 'Données insuffisantes' : I18N::number($trio) . ' fiche(s) avec les trois sources'),
            $this->ppdsStatisticsMetric('Fiches avec au moins une date exacte', $total === 0 ? null : $this->ppdsStatisticsRate($exact_dates, $total), '%', $total === 0 ? 'Données insuffisantes' : I18N::number($exact_dates) . ' fiche(s) concernée(s)'),
            $this->ppdsStatisticsMetric('Témoins ou parrains récurrents', $witness_value, $witness_unit, $witness_detail, 0),
        ];
    }

    private function ppdsStatisticsTechnicalRecords(array $individuals, array $families): array
    {
        $baptism_delays = [];

        foreach ($individuals as $person) {
            $birth_day = $this->ppdsStatisticsExactDay($person['birth'] ?? null);

            if ($birth_day === null) {
                continue;
            }

            $baptism_day = $this->ppdsStatisticsExactDay($person['baptism'] ?? null);

            if ($baptism_day === null) {
                $baptism_day = $this->ppdsStatisticsExactDay($person['christening'] ?? null);
            }

            if ($baptism_day === null) {
                continue;
            }

            $delay = $baptism_day - $birth_day;

            if ($delay >= 0 && $delay <= 3650) {
                $baptism_delays[] = $delay;
            }
        }

        $unions_by_person = [];

        foreach ($families as $family) {
            $marriage_day = $this->ppdsStatisticsExactDay($family['marriage'] ?? null);
            $spouses = $this->ppdsStatisticsFamilySpouses($family, $individuals);

            if ($marriage_day === null || count($spouses) !== 2) {
                continue;
            }

            foreach ($spouses as $index => $spouse) {
                $other = $spouses[1 - $index];
                $unions_by_person[$spouse['xref']][] = [
                    'day' => $marriage_day,
                    'death_day' => $this->ppdsStatisticsExactDay($other['death'] ?? null),
                ];
            }
        }

        $remarriage_delays = [];

        foreach ($unions_by_person as $unions) {
            usort($unions, static fn (array $a, array $b): int => $a['day'] <=> $b['day']);

            for ($i = 1, $count = count($unions); $i < $count; $i++) {
                $previous_death = $unions[$i - 1]['death_day'];
                $current_day = $unions[$i]['day'];

                if ($previous_death === null || $current_day < $previous_death) {
                    continue;
                }

                $delay = ($current_day - $previous_death) / 365.25;

                if ($delay >= 0 && $delay <= 150) {
                    $remarriage_delays[] = $delay;
                }
            }
        }

        $alternate_names = 0;
        $with_media = 0;

        foreach ($individuals as $person) {
            if (!empty($person['alternate_names'])) {
                $alternate_names++;
            }

            if (!empty($person['media_count'])) {
                $with_media++;
            }
        }

        $relations = $this->ppdsStatisticsRelations($individuals, $families);
        $families_with_witnesses = 0;
        $non_family_marriages = 0;
        $officer_keys = [];
        $officer_occurrences = 0;

        foreach ($families as $family) {
            $circle = [];

            foreach ($this->ppdsStatisticsFamilySpouses($family, $individuals) as $spouse) {
                $circle[$spouse['xref']] = true;

                foreach (array_keys($relations['parents'][$spouse['xref']] ?? []) as $parent_xref) {
                    $circle[$parent_xref] = true;

                    foreach (array_keys($relations['children'][$parent_xref] ?? []) as $sibling_xref) {
                        $circle[$sibling_xref] = true;
                    }
                }
            }

            foreach ($this->ppdsStatisticsFamilyChildren($family, $individuals) as $child) {
                $circle[$child['xref']] = true;
            }

            $circle_names = [];

            foreach (array_keys($circle) as $xref) {
                if (!isset($individuals[$xref])) {
                    continue;
                }

                $key = $this->ppdsStatisticsNameKey($individuals[$xref]['name'] ?? '');

                if ($key !== '') {
                    $circle_names[$key] = true;
                }

                foreach ($individuals[$xref]['alternate_names'] ?? [] as $alternate_name) {
                    $alternate_key = $this->ppdsStatisticsNameKey($alternate_name);

                    if ($alternate_key !== '') {
                        $circle_names[$alternate_key] = true;
                    }
                }
            }

            $witnesses = $family['witnesses'] ?? [];

            if ($witnesses !== []) {
                $families_with_witnesses++;
            }

            $non_family = false;

            foreach ($witnesses as $witness) {
                if (preg_match('/^@([^@]+)@$/', $witness, $match) === 1) {
                    if (!isset($individuals[$match[1]])) {
                        continue;
                    }

                    if (!isset($circle[$match[1]])) {
                        $non_family = true;
                        break;
                    }

                    continue;
                }

                $key = $this->ppdsStatisticsNameKey($witness);

                if ($key !== '' && !isset($circle_names[$key])) {
                    $non_family = true;
                    break;
                }
            }

            if ($non_family) {
                $non_family_marriages++;
            }
        }

        foreach (array_merge(array_values($individuals), array_values($families)) as $record) {
            foreach ($record['officiants'] ?? [] as $officiant) {
                $key = $this->ppdsStatisticsNameKey($officiant);

                if ($key === '') {
                    continue;
                }

                $officer_keys[$key] = true;
                $officer_occurrences++;
            }
        }

        $total = count($individuals);
        $baptism_detail = $this->ppdsStatisticsDetail(count($baptism_delays), 'baptême(s) avec dates exactes');

        return [
            $this->ppdsStatisticsMetric('Délai moyen baptême–naissance', $baptism_delays === [] ? null : array_sum($baptism_delays) / count($baptism_delays), 'jour(s)', $baptism_detail),
            $this->ppdsStatisticsMetric('Délai maximal baptême–naissance', $baptism_delays === [] ? null : max($baptism_delays), 'jour(s)', $baptism_detail, 0),
            $this->ppdsStatisticsMetric('Remariage le plus rapide après un décès', $remarriage_delays === [] ? null : min($remarriage_delays), 'ans', $this->ppdsStatisticsDetail(count($remarriage_delays), 'remariage(s) analysé(s)')),
            $this->ppdsStatisticsMetric('Fiches avec prénom alternatif ou surnom', $total === 0 ? null : $this->ppdsStatisticsRate($alternate_names, $total), '%', $total === 0 ? 'Données insuffisantes' : I18N::number($alternate_names) . ' fiche(s) sur ' . I18N::number($total)),
            $this->ppdsStatisticsMetric('Fiches avec média ou document', $total === 0 ? null : $this->ppdsStatisticsRate($with_media, $total), '%', $total === 0 ? 'Données insuffisantes' : I18N::number($with_media) . ' fiche(s) sur ' . I18N::number($total)),
            $this->ppdsStatisticsMetric('Mariages avec témoin non familial', $families_with_witnesses === 0 ? null : $this->ppdsStatisticsRate($non_family_marriages, $families_with_witnesses), '%', $families_with_witnesses === 0 ? 'Données insuffisantes' : I18N::number($non_family_marriages) . ' mariage(s) sur ' . I18N::number($families_with_witnesses) . ' avec témoin(s)'),
            $this->ppdsStatisticsMetric('Officiers d’état civil distincts', $officer_occurrences === 0 ? null : count($officer_keys), 'officier(s)', $officer_occurrences === 0 ? 'Données insuffisantes' : I18N::number($officer_occurrences) . ' occurrence(s) avec officier', 0),
        ];
    }

    private function ppdsStatisticsTreeStructureUnavailable(string $detail): array
    {
        return [
            $this->ppdsStatisticsMetric('Taux d’implexe', null, '%', $detail),
            $this->ppdsStatisticsMetric('Personne apparaissant plusieurs fois comme ancêtre', null, 'occurrence(s)', $detail, 0),
            $this->ppdsStatisticsMetric('Complétude par génération', null, '%', $detail),
            $this->ppdsStatisticsMetric('Équilibre des branches paternelle et maternelle', null, '%', $detail),
        ];
    }

    private function ppdsStatisticsTreeStructure(Tree $tree, array $individuals, array $families): array
    {
        $requested = trim((string) $tree->getPreference('PEDIGREE_ROOT_ID'));

        if ($requested === '') {
            return $this->ppdsStatisticsTreeStructureUnavailable('Individu par défaut non défini');
        }

        $root_xref = $requested;

        if (!isset($individuals[$root_xref])) {
            $root_xref = $this->resolveIndividualXref($tree, $requested);
        }

        if ($root_xref === null || !isset($individuals[$root_xref])) {
            return $this->ppdsStatisticsTreeStructureUnavailable('Racine introuvable ou non visible');
        }

        $family_children = [];

        foreach ($families as $family_xref => $family) {
            foreach ($family['children'] as $child_xref) {
                $family_children[(string) $child_xref][] = (string) $family_xref;
            }
        }

        $parents = function (array $person, bool $first_only = true) use ($families, $family_children, $individuals): array {
            $family_xrefs = $person['parent_families'] ?? [];

            if ($family_xrefs === []) {
                $family_xrefs = $family_children[$person['xref']] ?? [];
            }

            $result = [];

            foreach ($family_xrefs as $family_xref) {
                if (!isset($families[$family_xref])) {
                    continue;
                }

                $family = $families[$family_xref];

                foreach (['husband', 'wife'] as $key) {
                    $xref = $family[$key];

                    if ($xref !== null && isset($individuals[$xref])) {
                        $result[] = (string) $xref;
                    }
                }

                if ($first_only) {
                    break;
                }
            }

            return array_values(array_unique($result));
        };

        $current = [(string) $root_xref];
        $visited = [(string) $root_xref => true];
        $rows = [];

        for ($generation = 0; $generation < 31 && $current !== []; $generation++) {
            $theoretical = 2 ** $generation;
            $actual = count($current);
            $rows[] = $this->ppdsStatisticsMetric('Complétude — génération ' . $generation, $this->ppdsStatisticsRate($actual, $theoretical), '%', I18N::number($actual) . ' / ' . I18N::number($theoretical) . ' fiche(s)');
            $next = [];

            foreach ($current as $xref) {
                foreach ($parents($individuals[$xref], true) as $parent_xref) {
                    if (isset($visited[$parent_xref])) {
                        continue;
                    }

                    $visited[$parent_xref] = true;
                    $next[] = $parent_xref;
                }
            }

            $current = $next;
        }

        $occurrences = [];
        $queue = [[(string) $root_xref, 0]];
        $cursor = 0;
        $limited = false;

        while ($cursor < count($queue)) {
            if ($cursor >= self::MAX_ANCESTORS) {
                $limited = true;
                break;
            }

            [$xref, $depth] = $queue[$cursor++];

            if ($depth >= 20) {
                continue;
            }

            $occurrences[$xref] = ($occurrences[$xref] ?? 0) + 1;

            foreach ($parents($individuals[$xref], false) as $parent_xref) {
                $queue[] = [$parent_xref, $depth + 1];
            }
        }

        unset($occurrences[(string) $root_xref]);
        $unique_ancestors = count($occurrences);
        $duplicate_ancestors = 0;
        $maximum_repetitions = 0;

        foreach ($occurrences as $count) {
            $maximum_repetitions = max($maximum_repetitions, $count);

            if ($count > 1) {
                $duplicate_ancestors++;
            }
        }

        array_unshift($rows,
            $this->ppdsStatisticsMetric('Taux d’implexe', $unique_ancestors === 0 ? null : $this->ppdsStatisticsRate($duplicate_ancestors, $unique_ancestors), '%', $unique_ancestors === 0 ? 'Données insuffisantes' : I18N::number($duplicate_ancestors) . ' ancêtre(s) en double · ' . I18N::number($unique_ancestors) . ' ancêtre(s) unique(s)'),
            $this->ppdsStatisticsMetric('Personne apparaissant plusieurs fois comme ancêtre', $unique_ancestors === 0 ? null : $maximum_repetitions, 'occurrence(s)', $unique_ancestors === 0 ? 'Données insuffisantes' : I18N::number($duplicate_ancestors) . ' personne(s) avec au moins deux passages', 0)
        );

        if ($limited) {
            $rows[] = $this->ppdsStatisticsMetric('Limite du calcul d’implexe', null, '', '10 000 passages ou 20 générations atteints');
        }

        $root_family_xrefs = $individuals[$root_xref]['parent_families'] ?? [];

        if ($root_family_xrefs === []) {
            $root_family_xrefs = $family_children[$root_xref] ?? [];
        }

        $roles = ['father' => null, 'mother' => null];

        foreach ($root_family_xrefs as $family_xref) {
            if (!isset($families[$family_xref])) {
                continue;
            }

            $family = $families[$family_xref];

            foreach (['husband' => 'father', 'wife' => 'mother'] as $key => $role) {
                $xref = $family[$key];

                if ($xref !== null && isset($individuals[$xref])) {
                    $roles[$role] = (string) $xref;
                }
            }

            break;
        }

        $branch_counts = ['father' => 0, 'mother' => 0];
        $branch_sex = [
            'father' => ['M' => 0, 'F' => 0, 'U' => 0],
            'mother' => ['M' => 0, 'F' => 0, 'U' => 0],
        ];

        foreach (['father', 'mother'] as $role) {
            if ($roles[$role] === null) {
                continue;
            }

            $queue = [$roles[$role]];
            $seen = [$roles[$role] => true];
            $cursor = 0;

            while ($cursor < count($queue) && count($seen) <= self::MAX_ANCESTORS) {
                $xref = $queue[$cursor++];
                $branch_counts[$role]++;
                $sex = strtoupper((string) ($individuals[$xref]['sex'] ?? 'U'));

                if (!isset($branch_sex[$role][$sex])) {
                    $sex = 'U';
                }

                $branch_sex[$role][$sex]++;

                foreach ($parents($individuals[$xref], false) as $parent_xref) {
                    if (isset($seen[$parent_xref])) {
                        continue;
                    }

                    $seen[$parent_xref] = true;
                    $queue[] = $parent_xref;
                }
            }
        }

        $branch_total = $branch_counts['father'] + $branch_counts['mother'];
        $rows[] = $this->ppdsStatisticsMetric('Branche paternelle', $branch_total === 0 ? null : $this->ppdsStatisticsRate($branch_counts['father'], $branch_total), '%', $branch_total === 0 ? 'Données insuffisantes' : I18N::number($branch_counts['father']) . ' personne(s) dans la branche');
        $rows[] = $this->ppdsStatisticsMetric('Branche maternelle', $branch_total === 0 ? null : $this->ppdsStatisticsRate($branch_counts['mother'], $branch_total), '%', $branch_total === 0 ? 'Données insuffisantes' : I18N::number($branch_counts['mother']) . ' personne(s) dans la branche');

        foreach (['father' => 'paternelle', 'mother' => 'maternelle'] as $role => $label) {
            $known = $branch_sex[$role]['F'] + $branch_sex[$role]['M'];
            $rows[] = $this->ppdsStatisticsMetric(
                'Branche ' . $label . ' — filles / garçons',
                $known === 0 ? null : I18N::number($branch_sex[$role]['F']) . ' / ' . I18N::number($branch_sex[$role]['M']),
                '',
                $branch_counts[$role] === 0 ? 'Données insuffisantes' : I18N::number($known) . ' fiche(s) avec sexe connu · ' . I18N::number($branch_sex[$role]['U']) . ' sexe(s) inconnu(s)'
            );
        }

        return $rows;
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
