<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\PlaceLocation;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;

trait PpdsMapTrait
{
    private const int MAP_CLUSTER_PRECISION = 2;

    /* ---------------------------------------------------------------------
     * CARTE DE DISPERSION
     * ------------------------------------------------------------------ */

    private function mapSection(Tree $tree, int $block_id): string
    {
        $default_mode = $this->getBlockSetting($block_id, 'mode', self::DEFAULT_MODE);
        $mode_parameter = 'ppds_map_mode_' . $block_id;
        $series_parameter = 'ppds_map_series_' . $block_id;
        $requested_mode = $_GET[$mode_parameter] ?? null;
        $mode = is_string($requested_mode) && in_array($requested_mode, ['sosa', 'branches', 'both'], true)
            ? $requested_mode
            : $default_mode;

        if (!in_array($mode, ['sosa', 'branches', 'both'], true)) {
            $mode = self::DEFAULT_MODE;
        }

        $mode_selector = $this->mapModeSelector($mode, $mode_parameter, $series_parameter);
        $height      = max(240, (int) $this->getBlockSetting($block_id, 'height', self::DEFAULT_HEIGHT));
        $generations = self::GENERATIONS;
        $access_level = Auth::check() ? null : Auth::PRIV_HIDE;
        $is_member    = $access_level === null;

        // Racine de la carte : le choix du visiteur s'il en a fait un, sinon
        // l'individu par défaut de l'arbre (préférences webtrees).
        // Les BRANCHES (Sosa 8-15) restent ancrées à la racine de l'arbre,
        // conformément à la convention du site.
        // (v1.1.13 : resolveRoot() n'est plus appelé deux fois.)
        $root = $this->resolveRoot($tree, '', $access_level)['person'];

        if ($root !== null && $this->mapPersonIsHidden($root, $access_level)) {
            $root = null;
        }

        // Index de repli : coordonnées des lieux partagés (_LOC).
        $loc_index = $this->sharedPlaceIndex($tree, $access_level);

        if ($root === null && !$is_member) {
            $individuals = DB::table('individuals')
                ->where('i_file', '=', $tree->id())
                ->where('i_gedcom', 'LIKE', '%' . "\n" . '2 PLAC%')
                ->orderBy('i_id')
                ->get(['i_id', 'i_gedcom']);

            foreach ($individuals as $row) {
                $candidate = Registry::individualFactory()->make((string) $row->i_id, $tree, $row->i_gedcom);

                if (!$candidate instanceof Individual || !$candidate->canShow($access_level) || !$candidate->canShowName($access_level) || $this->mapPersonIsHidden($candidate, $access_level)) {
                    continue;
                }

                foreach ($this->placeFacts($candidate, $tree, $access_level) as $fact) {
                    $coords = $fact['coords']
                        ?? $loc_index[strtolower(trim($fact['place']))]
                        ?? $loc_index[strtolower(trim(explode(',', $fact['place'])[0]))]
                        ?? null;

                    if ($coords !== null) {
                        $root = $candidate;
                        break 2;
                    }
                }
            }
        }

        $racine_carte = $root;

        $xref_visiteur = $this->visitorXref($tree);

        if ($xref_visiteur !== null) {
            $choisi = Registry::individualFactory()->make($xref_visiteur, $tree);

            if ($choisi instanceof Individual && $choisi->canShow($access_level) && !$this->mapPersonIsHidden($choisi, $access_level)) {
                $racine_carte = $choisi;
            }
        }

        if ($root === null) {
            if (!$is_member) {
                $message = $access_level !== null
                    ? 'La carte de dispersion ne contient aucune donnée géolocalisée pour le moment.'
                    : 'La carte de dispersion ne contient aucune donnée publique pour le moment.';

                return $mode_selector . '<div class="alert alert-info m-2">' . $message . '</div>';
            }

            return $mode_selector . '<div class="alert alert-warning m-2">'
                . 'La racine de la carte est l’individu par défaut de l’arbre : il est introuvable ou non visible. Vérifiez-le dans les préférences de l’arbre ('
                . $this->treePreferencesLink($tree) . ').</div>';
        }

        $series = [];

        // Série « ancêtres Sosa » : centrée sur le choix du visiteur.
        if ($mode === 'sosa' || $mode === 'both') {
            if ($racine_carte !== null) {
                $sosa = $this->sosaAncestors($racine_carte, $generations, $access_level);

                $series[] = [
                    'id'     => 'sosa',
                    'prefix' => 'Ancêtres de ',
                    'name'   => $this->displayName($racine_carte, $access_level),
                    'color'  => self::SOSA_COLOR,
                    'sosa'   => true,
                    'people' => $sosa['people'],
                    'url'    => $is_member ? $this->ancestorsUrl($racine_carte) : '',
                ];
            }
        }

        // Séries « branches ».
        if ($mode === 'branches' || $mode === 'both') {
            // Branches automatiques PPDS : une série par Sosa 8 à 15.
            // Chaque série part de l'ancêtre souche de la branche (le plus
            // éloigné sur la lignée paternelle) et couvre toute sa descendance.
            $sosa_people = $this->sosaAncestors($root, 4, $access_level)['people'];

            for ($number = 8; $number <= 15; $number++) {
                if (!isset($sosa_people[$number])) {
                    continue;
                }

                $ancestor = $this->paternalFounder($sosa_people[$number], $access_level);

                $series[] = [
                    'id'     => 'branch-' . $number,
                    'prefix' => 'Descendants de ',
                    'name'   => $this->mapPersonIsHidden($ancestor, $access_level)
                        ? 'Confidentiel'
                        : $this->displayName($ancestor, $access_level),
                    'color'  => $this->sosaColor($number),
                    'people' => [$ancestor->xref() => $ancestor]
                        + $this->descendants($ancestor, self::MAX_PEOPLE_PER_SERIES, $access_level),
                    'url'    => $is_member ? $this->descendantsUrl($ancestor) : '',
                ];
            }
        }

        foreach ($series as &$series_item) {
            $series_item['people'] = array_filter(
                $series_item['people'],
                fn ($person): bool => $person instanceof Individual && $person->canShow($access_level) && $person->canShowName($access_level) && !$this->mapPersonIsHidden($person, $access_level)
            );
        }
        unset($series_item);

        $series = array_values(array_filter(
            $series,
            static fn (array $item): bool => $item['people'] !== []
        ));

        $all_series = $series;
        $selected_series = $_GET[$series_parameter] ?? '';

        if (!is_string($selected_series)) {
            $selected_series = '';
        }

        if ($selected_series !== '') {
            $filtered_series = array_values(array_filter(
                $series,
                static fn (array $item): bool => ($item['id'] ?? '') === $selected_series
            ));

            if ($filtered_series === []) {
                $selected_series = '';
            } else {
                $series = $filtered_series;
            }
        }

        $places      = [];
        $facts_total = 0;
        $facts_seen  = 0;

        foreach ($series as $si => $s) {
            foreach ($s['people'] as $person) {
                if (!$person instanceof Individual || !$person->canShow($access_level) || $this->mapPersonIsHidden($person, $access_level)) {
                    continue;
                }

                foreach ($this->placeFacts($person, $tree, $access_level) as $pf) {
                    $facts_seen++;
                    $coords = $pf['coords'];

                    if ($coords === null) {
                        $coords = $loc_index[strtolower(trim($pf['place']))]
                            ?? $loc_index[strtolower(trim(explode(',', $pf['place'])[0]))]
                            ?? null;
                    }

                    if ($coords === null) {
                        continue;
                    }

                    $facts_total++;
                    $key = $si . '|' . round($coords[0], self::MAP_CLUSTER_PRECISION) . '|' . round($coords[1], self::MAP_CLUSTER_PRECISION);

                    if (!isset($places[$key])) {
                        $places[$key] = [
                            'lat'   => $coords[0],
                            'lon'   => $coords[1],
                            'name'  => $pf['place'],
                            'color' => $s['color'],
                            'sosa'  => (bool) ($s['sosa'] ?? false),
                            'count' => 0,
                            'items' => [],
                            'item_keys' => [],
                            'names' => [],
                        ];
                    }

                    $item = sprintf(
                        '<li>%s<span class="small text-muted"> — %s%s</span></li>',
                        $pf['name'],
                        e($pf['event']),
                        $pf['date'] !== '' ? ' (' . e($pf['date']) . ')' : ''
                    );

                    $places[$key]['names'][$pf['place']] = true;
                    $item_key = $item . '|' . $pf['place'];

                    if (in_array($item_key, $places[$key]['item_keys'], true)) {
                        continue;
                    }

                    $places[$key]['item_keys'][] = $item_key;
                    $places[$key]['count']++;

                    if (count($places[$key]['items']) < self::MAX_POPUP_ITEMS) {
                        $places[$key]['items'][] = $item;
                    }
                }
            }
        }

        $debug = sprintf(
            'Diagnostic : %d faits avec lieu examinés, %d géolocalisés, %d lieux partagés indexés.',
            $facts_seen,
            $facts_total,
            count($loc_index)
        );

        $places = array_values($places);

        // Les ancêtres Sosa sont dessinés en dernier, donc au premier plan.
        usort($places, static fn (array $a, array $b): int => (int) $a['sosa'] <=> (int) $b['sosa']);

        return $mode_selector . $this->mapHtml($block_id, $height, $places, $all_series, $facts_total, $debug, $access_level, $selected_series);
    }

    private function mapModeSelector(string $mode, string $parameter, string $series_parameter): string
    {
        $options = [
            'sosa' => 'Ancêtres Sosa',
            'branches' => 'Descendants des branches',
            'both' => 'Les deux',
        ];
        $query = $_GET;
        unset($query[$series_parameter]);

        $buttons = '';

        foreach ($options as $value => $label) {
            $query[$parameter] = $value;
            $url = $this->mapUrl($query);
            $class = $value === $mode ? 'btn-primary' : 'btn-outline-secondary';

            $buttons .= '<a class="btn btn-sm ' . $class . '" href="' . e($url) . '"'
                . ($value === $mode ? ' aria-current="true"' : '') . '>' . e($label) . '</a>';
        }

        return '<div class="ppds-map-modes mb-2">'
            . '<strong>Population cartographiée :</strong>'
            . '<div class="btn-group btn-group-sm mt-1" role="group" aria-label="Population cartographiée">'
            . $buttons
            . '</div></div>';
    }

    private function mapUrl(array $query): string
    {
        $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/index.php', PHP_URL_PATH);

        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) {
            $path = '/index.php';
        }

        return $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function mapPersonIsHidden(Individual $person, int|null $access_level): bool
    {
        static $cache = [];

        if ($access_level !== Auth::PRIV_HIDE) {
            return false;
        }

        $key = $person->tree()->id() . '|' . $person->xref();

        return $cache[$key] ??= !$person->isDead();
    }

    /**
     * Événements géographiques d'un individu :
     * naissance / baptême / décès / sépulture + mariages.
     *
     * @return list<array<string,mixed>>
     */
    private function placeFacts(Individual $person, Tree $tree, int|null $access_level = null): array
    {
        $out = [];

        if (!$person->canShow($access_level) || !$person->canShowName($access_level) || $this->mapPersonIsHidden($person, $access_level)) {
            return $out;
        }

        foreach ($person->facts(['BIRT', 'CHR', 'BAPM', 'DEAT', 'BURI'], false, $access_level) as $fact) {
            if ($fact->canShow($access_level)) {
                $this->addPlaceFact($out, $fact, $person, $tree, $access_level);
            }
        }

        foreach ($person->spouseFamilies($access_level) as $family) {
            if (!$family->canShow($access_level)) {
                continue;
            }

            foreach ($family->facts(['MARR'], false, $access_level) as $fact) {
                if ($fact->canShow($access_level)) {
                    $this->addPlaceFact($out, $fact, $person, $tree, $access_level);
                }
            }
        }

        return $out;
    }

    /**
     * @param list<array<string,mixed>> $out
     */
    private function addPlaceFact(array &$out, Fact $fact, Individual $person, Tree $tree, int|null $access_level = null): void
    {
        $gedcom_name = $fact->place()->gedcomName();

        if ($gedcom_name === '') {
            return;
        }

        $lat = $fact->latitude();
        $lon = $fact->longitude();

        if ($lat === null || $lon === null) {
            $location = new PlaceLocation($gedcom_name);
            $lat      = $location->latitude();
            $lon      = $location->longitude();
        }

        $coords = null;

        if ($lat !== null && $lon !== null && !((float) $lat === 0.0 && (float) $lon === 0.0)) {
            $coords = [(float) $lat, (float) $lon];
        }

        // Lieux partagés (Vesta / GEDCOM-L) : lien « 3 _LOC @XREF@ ».
        if ($coords === null) {
            $fact_gedcom = $access_level === null ? $this->ppdsPrivatizeFactGedcom($fact) : $fact->gedcom();
            $coords      = $this->sharedPlaceCoords($fact_gedcom, $tree, $access_level);
        }

        $date = $fact->date();

        $out[] = [
            'place'  => $gedcom_name,
            'event'  => strip_tags($fact->label()),
            'date'   => strip_tags($date->display()),
            'name'   => $this->displayLinkedName($person, $access_level),
            'coords' => $coords,
        ];
    }

    /**
     * @return array{0:float,1:float}|null
     */
    private function sharedPlaceCoords(string $fact_gedcom, Tree $tree, int|null $access_level = null): array|null
    {
        if (preg_match('/^\d _LOC @([^@]+)@$/m', $fact_gedcom, $m) !== 1) {
            return null;
        }

        $record = Registry::locationFactory()->make($m[1], $tree);

        if ($record === null) {
            return null;
        }

        $gedcom = $this->ppdsVisibleRecordGedcom($record, $access_level);

        return $gedcom === '' ? null : $this->coordsFromGedcom($gedcom);
    }

    /**
     * @return array{0:float,1:float}|null
     */
    private function coordsFromGedcom(string $gedcom): array|null
    {
        if (preg_match('/^[23] LATI\s+(.+)$/m', $gedcom, $ml) !== 1) {
            return null;
        }

        if (preg_match('/^[23] LONG\s+(.+)$/m', $gedcom, $mg) !== 1) {
            return null;
        }

        $lat = $this->parseCoordinate($ml[1]);
        $lon = $this->parseCoordinate($mg[1]);

        if ($lat === null || $lon === null) {
            return null;
        }

        return [$lat, $lon];
    }

    /**
     * Index des coordonnées des lieux partagés (enregistrements _LOC).
     * Clés : nom complet et premier segment, en minuscules.
     *
     * Les enregistrements _LOC sont lus dans la table « other ».
     *
     * @return array<string,array{0:float,1:float}>
     */
    private function sharedPlaceIndex(Tree $tree, int|null $access_level = null): array
    {
        static $cache = [];

        $access_level ??= Auth::accessLevel($tree);
        $cache_key = $tree->id() . '|' . $access_level;

        if (isset($cache[$cache_key])) {
            return $cache[$cache_key];
        }

        $index = [];

        try {
            $xrefs = DB::table('other')
                ->where('o_file', '=', $tree->id())
                ->where('o_type', '=', '_LOC')
                ->pluck('o_id');
        } catch (\Throwable) {
            return $cache[$cache_key] = $index;
        }

        foreach ($xrefs as $xref) {
            $record = Registry::locationFactory()->make((string) $xref, $tree);

            if ($record === null) {
                continue;
            }

            $gedcom = $this->ppdsVisibleRecordGedcom($record, $access_level);

            if ($gedcom === '') {
                continue;
            }

            if (preg_match('/^1 NAME (.+)$/m', $gedcom, $m) !== 1) {
                continue;
            }

            $coords = $this->coordsFromGedcom($gedcom);

            if ($coords === null) {
                continue;
            }

            $name = trim($m[1]);

            $index[strtolower($name)] = $coords;
            $index[strtolower(trim(explode(',', $name)[0]))] ??= $coords;
        }

        return $cache[$cache_key] = $index;
    }

    /**
     * Conversion d'une valeur LATI/LONG GEDCOM (« N50.2000 », « W3.8 », « 3.8167 »).
     */
    private function parseCoordinate(string $value): float|null
    {
        $value    = trim($value);
        $negative = preg_match('/^([SW])/i', $value) === 1;

        $value = (string) preg_replace('/[^0-9.,+\-]/', '', $value);
        $value = str_replace(',', '.', $value);

        if ($value === '' || !is_numeric($value)) {
            return null;
        }

        $decimal = (float) $value;

        return $negative ? -$decimal : $decimal;
    }

    /**
     * @param list<array<string,mixed>> $places
     * @param list<array<string,mixed>> $series
     */
    private function mapHtml(int $block_id, int $height, array $places, array $series, int $facts_total, string $debug, int|null $access_level = null, string $selected_series = ''): string
    {
        $map_id = 'ppds-map-' . $block_id;
        $legend = $this->legendHtml($series, $facts_total, $access_level, $block_id, $selected_series);

        if ($places === []) {
            $is_member = $access_level === null ? Auth::check() : false;
            $admin_link = $is_member
                ? '<a href="' . e($this->frontControllerPrefix() . '%2Fadmin%2Fmap-data') . '">' . e('Renseignez les coordonnées des lieux') . '</a><br>'
                : '';

            return '<div class="alert alert-info m-2">'
                . e($is_member || $access_level !== null ? 'Aucun lieu géolocalisé pour le moment.' : 'Aucun lieu public géolocalisé pour le moment.') . ' '
                . $admin_link
                . e('(Latitude & Longitude)')
                . '</div>'
                . '<div class="small text-muted ms-2">' . e($debug) . '</div>'
                . $legend;
        }

        $is_fullscreen = ($_GET['ppds_map_fullscreen'] ?? null) === '1';
        $fullscreen_query = $_GET;
        $fullscreen_query['ppds_map_fullscreen'] = '1';
        unset($fullscreen_query['ppds_fullscreen']);
        $fullscreen_url = $this->mapUrl($fullscreen_query);
        $close_query = $_GET;
        unset($close_query['ppds_map_fullscreen']);
        $close_url = $this->mapUrl($close_query);
        $wrapper_class = $is_fullscreen ? 'ppds-map-wrapper ppds-map-fullscreen' : 'ppds-map-wrapper';
        $fullscreen_control = $is_fullscreen
            ? '<a class="btn btn-sm btn-outline-secondary ppds-map-fullscreen-button" href="' . e($close_url) . '">Fermer le plein écran</a>'
            : '<a class="btn btn-sm btn-outline-secondary ppds-map-fullscreen-button" href="' . e($fullscreen_url) . '" target="_blank" rel="noopener">Plein écran</a>';

        $markers = [];

        foreach ($places as $p) {
            $place_name = isset($p['names']) && $p['names'] !== []
                ? implode(' / ', array_keys($p['names']))
                : $p['name'];
            $count = max(1, (int) $p['count']);
            $radius = ($p['sosa'] ? 5 : 10) + min(20, (int) floor(log($count, 2)) * 2);

            $popup = '<div style="min-width:200px"><strong>' . e($place_name) . '</strong>'
                . '<ul class="mb-0 ps-3">' . implode('', $p['items'])
                . ($p['count'] > self::MAX_POPUP_ITEMS ? '<li>… +' . ($p['count'] - self::MAX_POPUP_ITEMS) . ' autres</li>' : '')
                . '</ul></div>';

            $markers[] = [
                'lat'   => $p['lat'],
                'lon'   => $p['lon'],
                'color' => $p['color'],
                'r'     => $radius,
                'count' => $count,
                'fill'  => $p['sosa'] ? 0.95 : 0.45,
                'popup' => $popup,
            ];
        }

        $json = json_encode($markers, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);

        return <<<HTML
<div class="{$wrapper_class}">
  {$fullscreen_control}
  <div id="{$map_id}" class="ppds-map-canvas" style="height:{$height}px;border-radius:4px;z-index:0;"></div>
  {$legend}
</div>
<style>
.ppds-map-wrapper{position:relative;}
.ppds-map-fullscreen-button{position:absolute;top:.5rem;right:.5rem;z-index:1000;}
.ppds-map-fullscreen{position:fixed!important;inset:0!important;z-index:2147483000!important;display:flex;flex-direction:column;background:#fff!important;padding:.75rem!important;overflow:hidden!important;}
.ppds-map-fullscreen .ppds-map-canvas{flex:1 1 auto;height:auto!important;min-height:0;}
.ppds-map-fullscreen .ppds-legend{flex:0 0 auto;max-height:30vh;overflow:auto;}
</style>
<script>
(function () {
  var LEAFLET_JS  = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
  var LEAFLET_CSS = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
  var MAP_ID = '{$map_id}';
  var MARKERS = {$json};

  function addCss() {
    if (document.querySelector('link[href="' + LEAFLET_CSS + '"]')) { return; }
    var l = document.createElement('link');
    l.rel = 'stylesheet'; l.href = LEAFLET_CSS;
    document.head.appendChild(l);
  }

  function start() {
    addCss();
    // Évite le double diagnostic « Map container is already initialized »
    // quand la page est restaurée depuis le cache du navigateur (bouton
    // retour) : on ne réinitialise jamais une carte déjà créée.
    if (document.getElementById(MAP_ID) && document.getElementById(MAP_ID)._leaflet_id) { return; }
    var map = L.map(MAP_ID, { scrollWheelZoom: false }).setView([46.6, 2.4], 6);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 18,
      referrerPolicy: 'strict-origin-when-cross-origin',
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
    }).addTo(map);

    var layers = [];
    MARKERS.forEach(function (p) {
      var m;
      if (p.count > 1) {
        m = L.marker([p.lat, p.lon], {
          icon: L.divIcon({
            className: 'ppds-map-cluster',
            html: '<span class="ppds-map-cluster-number">' + p.count + '</span>',
            iconSize: [p.r * 2, p.r * 2],
            iconAnchor: [p.r, p.r]
          })
        });
      } else {
        m = L.circleMarker([p.lat, p.lon], {
          radius: p.r, weight: 2,
          color: p.color, fillColor: p.color, fillOpacity: p.fill
        });
      }
      m.bindPopup(p.popup, { maxHeight: 220 });
      m.addTo(map);
      if (p.count > 1) {
        var element = m.getElement();
        if (element) { element.style.borderColor = p.color; }
      }
      layers.push(m);
    });

    if (layers.length > 0) {
      map.fitBounds(L.featureGroup(layers).getBounds().pad(0.15));
    }
  }

  if (window.L) {
    start();
  } else {
    window.__ppdsQueue = window.__ppdsQueue || [];
    window.__ppdsQueue.push(start);
    if (!document.getElementById('ppds-leaflet-js')) {
      var s = document.createElement('script');
      s.id = 'ppds-leaflet-js';
      s.src = LEAFLET_JS;
      s.onload = function () {
        window.__ppdsQueue.forEach(function (f) { f(); });
        window.__ppdsQueue = [];
      };
      document.head.appendChild(s);
    }
  }
})();
</script>
HTML;
    }

    /**
     * Légende : pastille, libellé sur une seule ligne.
     * Membre connecté : nom cliquable. Visiteur : libellé non cliquable + info-bulle.
     *
     * @param list<array<string,mixed>> $series
     */
    private function legendHtml(array $series, int $facts_total, int|null $access_level = null, int $block_id = 0, string $selected_series = ''): string
    {
        if ($series === []) {
            return '';
        }

        $guest         = $access_level !== null ? true : !Auth::check();
        $complete_data = $access_level !== null;
        $items = '';
        $series_parameter = 'ppds_map_series_' . $block_id;
        $reset = '';

        if ($selected_series !== '' && $block_id > 0) {
            $reset_query = $_GET;
            unset($reset_query[$series_parameter]);
            $reset = '<a class="btn btn-sm btn-outline-secondary mb-2" href="' . e($this->mapUrl($reset_query)) . '">Tous</a>';
        }

        foreach ($series as $s) {
            if ($guest && $complete_data) {
                $label = '<span>' . e($s['prefix'] . $s['name']) . '</span>';
            } elseif ($guest) {
                // Visiteur : texte non cliquable, avec info-bulle.
                $label = '<span class="ppds-confidential" title="' . e(self::CONFIDENTIAL_MESSAGE) . '">'
                    . e($s['prefix'] . $s['name']) . '</span>';
            } else {
                // Membre connecté : le nom est un lien vers la lignée.
                $label = e($s['prefix']) . '<a href="' . e($s['url']) . '">' . e($s['name']) . '</a>';
            }

            $badge = '<span class="badge ppds-badge" style="background-color:' . e($s['color']) . '">&nbsp;</span>';

            if ($block_id > 0 && ($s['id'] ?? '') !== '') {
                $series_query = $_GET;
                $series_query[$series_parameter] = $s['id'];
                $badge = '<a class="badge ppds-badge ppds-badge-link" href="' . e($this->mapUrl($series_query)) . '" style="background-color:' . e($s['color']) . '" title="Afficher cette série sur la carte"'
                    . ($selected_series === $s['id'] ? ' aria-current="true"' : '') . '>&nbsp;</a>';
            }

            $items .= sprintf(
                '<li class="ppds-legend-item">'
                . '%s '
                . '<span class="ppds-label">%s <span class="text-muted">(%d)</span></span></li>',
                $badge,
                $label,
                count($s['people'])
            );
        }

        $info_text = 'La taille de base est de 5 px pour Sosa et 10 px pour les branches ; elle augmente avec le nombre d’événements au même lieu. Les points proches sont regroupés au sein de chaque série : les groupes sont noirs avec le nombre en blanc et un liseré de la couleur de la série.';
        $info = '<details class="ppds-map-info">'
            . '<summary class="ppds-map-info-summary" aria-label="Explication de la carte" title="Explication de la carte">?</summary>'
            . '<div class="ppds-map-info-popup">' . e($info_text) . '</div>'
            . '</details>';

        return '<div class="ppds-legend mt-2">'
            . $reset
            . '<ul class="list-unstyled mb-0">' . $items . '</ul>'
            . '<div>' . sprintf('%d événement(s) géolocalisé(s).', $facts_total) . ' ' . $info . '</div>'
            . '</div>'
            . '<style>'
            . '.ppds-legend-item{display:flex;align-items:center;gap:.4rem;margin-bottom:.3rem;min-width:0;}'
            . '.ppds-badge{width:12px;height:12px;border:1px solid rgba(0,0,0,.25);padding:0;vertical-align:middle;flex:0 0 auto;}'
            . '.ppds-badge-link{display:inline-block;cursor:pointer;}'
            . '.ppds-badge-link[aria-current="true"]{outline:2px solid #333;outline-offset:1px;}'
            . '.ppds-map-cluster{display:flex;align-items:center;justify-content:center;box-sizing:border-box;border:2px solid #222;border-radius:50%;background:#222;color:#fff;box-shadow:0 0 0 1px rgba(255,255,255,.65);}'
            . '.ppds-map-cluster-number{color:#fff;font-size:10px;font-weight:bold;line-height:1;text-shadow:0 0 2px #000;}'
            . '.ppds-map-info{position:relative;display:inline-block;margin-left:.35rem;}'
            . '.ppds-map-info-summary{display:inline-flex;align-items:center;justify-content:center;width:1.25rem;height:1.25rem;border:1px solid #777;border-radius:50%;cursor:pointer;list-style:none;font-size:.8rem;font-weight:bold;line-height:1;}'
            . '.ppds-map-info-summary::-webkit-details-marker{display:none;}'
            . '.ppds-map-info[open] .ppds-map-info-summary{background:#333;color:#fff;border-color:#333;}'
            . '.ppds-map-info-popup{position:absolute;left:auto;right:0;top:1.6rem;z-index:1000;width:22rem;max-width:80vw;padding:.6rem;background:#fff;border:1px solid #bbb;border-radius:.25rem;box-shadow:0 .2rem .6rem rgba(0,0,0,.2);font-size:.85rem;font-weight:normal;}'
            . '.ppds-label{flex:1 1 auto;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:.9rem;}'
            . '.ppds-legend-item a{font-size:.9rem;}'
            . '.ppds-confidential{font-size:.9rem;cursor:help;}'
            . '</style>';
    }
}
