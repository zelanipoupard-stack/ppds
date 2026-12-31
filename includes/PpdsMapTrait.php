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

trait PpdsMapTrait
{
    /* ---------------------------------------------------------------------
     * CARTE DE DISPERSION
     * ------------------------------------------------------------------ */

    private function mapSection(Tree $tree, int $block_id): string
    {
        $mode        = $this->getBlockSetting($block_id, 'mode', self::DEFAULT_MODE);
        $height      = max(240, (int) $this->getBlockSetting($block_id, 'height', self::DEFAULT_HEIGHT));
        $generations = self::GENERATIONS;

        // Racine de la carte : le choix du visiteur s'il en a fait un, sinon
        // l'individu par défaut de l'arbre (préférences webtrees).
        // Les BRANCHES (Sosa 8-15) restent ancrées à la racine de l'arbre,
        // conformément à la convention du site.
        // (v1.1.13 : resolveRoot() n'est plus appelé deux fois.)
        $root = $this->resolveRoot($tree)['person'];

        $racine_carte = $root;

        $xref_visiteur = $this->visitorXref($tree);

        if ($xref_visiteur !== null) {
            $choisi = Registry::individualFactory()->make($xref_visiteur, $tree);

            if ($choisi instanceof Individual && $choisi->canShow()) {
                $racine_carte = $choisi;
            }
        }

        if ($root === null) {
            // Non connecté : la racine (souvent une personne vivante) est
            // masquée par la confidentialité webtrees — message discret,
            // sans lien d'administration.
            if (!Auth::check()) {
                return '<div class="alert alert-info m-2">'
                    . 'La carte de dispersion est visible une fois connecté à votre espace membre.'
                    . '</div>';
            }

            return '<div class="alert alert-warning m-2">'
                . 'La racine de la carte est l’individu par défaut de l’arbre : il est introuvable ou non visible. Vérifiez-le dans les préférences de l’arbre ('
                . $this->treePreferencesLink($tree) . ').</div>';
        }

        $series = [];

        // Série « ancêtres Sosa » : centrée sur le choix du visiteur.
        if ($mode === 'sosa' || $mode === 'both') {
            if ($racine_carte !== null) {
                $sosa = $this->sosaAncestors($racine_carte, $generations);

                $series[] = [
                    'prefix' => 'Ancêtres de ',
                    'name'   => $this->displayName($racine_carte),
                    'color'  => self::SOSA_COLOR,
                    'sosa'   => true,
                    'people' => $sosa['people'],
                    'url'    => $this->ancestorsUrl($racine_carte),
                ];
            }
        }

        // Séries « branches ».
        if ($mode === 'branches' || $mode === 'both') {
            // Branches automatiques PPDS : une série par Sosa 8 à 15.
            // Chaque série part de l'ancêtre souche de la branche (le plus
            // éloigné sur la lignée paternelle) et couvre toute sa descendance.
            $sosa_people = $this->sosaAncestors($root, 4)['people'];

            for ($number = 8; $number <= 15; $number++) {
                if (!isset($sosa_people[$number])) {
                    continue;
                }

                $ancestor = $this->paternalFounder($sosa_people[$number]);

                $series[] = [
                    'prefix' => 'Descendants de ',
                    'name'   => $this->displayName($ancestor),
                    'color'  => $this->sosaColor($number),
                    'people' => [$ancestor->xref() => $ancestor]
                        + $this->descendants($ancestor, self::MAX_PEOPLE_PER_SERIES),
                    'url'    => $this->descendantsUrl($ancestor),
                ];
            }
        }

        foreach ($series as &$series_item) {
            $series_item['people'] = array_filter(
                $series_item['people'],
                static fn ($person): bool => $person instanceof Individual && $person->canShow() && $person->canShowName()
            );
        }
        unset($series_item);

        $series = array_values(array_filter(
            $series,
            static fn (array $item): bool => $item['people'] !== []
        ));

        // Index de repli : coordonnées des lieux partagés (_LOC).
        $loc_index = $this->sharedPlaceIndex($tree);

        $places      = [];
        $facts_total = 0;
        $facts_seen  = 0;

        foreach ($series as $si => $s) {
            foreach ($s['people'] as $person) {
                if (!$person instanceof Individual || !$person->canShow()) {
                    continue;
                }

                foreach ($this->placeFacts($person, $tree) as $pf) {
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
                    $key = $si . '|' . round($coords[0], 5) . '|' . round($coords[1], 5);

                    if (!isset($places[$key])) {
                        $places[$key] = [
                            'lat'   => $coords[0],
                            'lon'   => $coords[1],
                            'name'  => $pf['place'],
                            'color' => $s['color'],
                            'sosa'  => (bool) ($s['sosa'] ?? false),
                            'count' => 0,
                            'items' => [],
                        ];
                    }

                    $item = sprintf(
                        '<li>%s<span class="small text-muted"> — %s%s</span></li>',
                        $pf['name'],
                        e($pf['event']),
                        $pf['date'] !== '' ? ' (' . e($pf['date']) . ')' : ''
                    );

                    // Dédoublonnage (même mariage via les deux époux, même personne
                    // présente dans plusieurs séries).
                    if (in_array($item, $places[$key]['items'], true)) {
                        continue;
                    }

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

        return $this->mapHtml($block_id, $height, $places, $series, $facts_total, $debug);
    }

    /**
     * Événements géographiques d'un individu :
     * naissance / baptême / décès / sépulture + mariages.
     *
     * @return list<array<string,mixed>>
     */
    private function placeFacts(Individual $person, Tree $tree): array
    {
        $out = [];

        if (!$person->canShow() || !$person->canShowName()) {
            return $out;
        }

        foreach ($person->facts(['BIRT', 'CHR', 'BAPM', 'DEAT', 'BURI']) as $fact) {
            if ($fact->canShow()) {
                $this->addPlaceFact($out, $fact, $person, $tree);
            }
        }

        foreach ($person->spouseFamilies() as $family) {
            if (!$family->canShow()) {
                continue;
            }

            foreach ($family->facts(['MARR']) as $fact) {
                if ($fact->canShow()) {
                    $this->addPlaceFact($out, $fact, $person, $tree);
                }
            }
        }

        return $out;
    }

    /**
     * @param list<array<string,mixed>> $out
     */
    private function addPlaceFact(array &$out, Fact $fact, Individual $person, Tree $tree): void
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
            $coords = $this->sharedPlaceCoords($this->ppdsPrivatizeFactGedcom($fact), $tree);
        }

        $date = $fact->date();

        $out[] = [
            'place'  => $gedcom_name,
            'event'  => strip_tags($fact->label()),
            'date'   => strip_tags($date->display()),
            'name'   => $this->displayLinkedName($person),
            'coords' => $coords,
        ];
    }

    /**
     * @return array{0:float,1:float}|null
     */
    private function sharedPlaceCoords(string $fact_gedcom, Tree $tree): array|null
    {
        if (preg_match('/^\d _LOC @([^@]+)@$/m', $fact_gedcom, $m) !== 1) {
            return null;
        }

        $record = Registry::locationFactory()->make($m[1], $tree);

        if ($record === null) {
            return null;
        }

        $gedcom = $this->ppdsVisibleRecordGedcom($record);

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
    private function sharedPlaceIndex(Tree $tree): array
    {
        static $cache = [];

        $cache_key = $tree->id() . '|' . Auth::accessLevel($tree);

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

            $gedcom = $this->ppdsVisibleRecordGedcom($record);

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
    private function mapHtml(int $block_id, int $height, array $places, array $series, int $facts_total, string $debug): string
    {
        $map_id = 'ppds-map-' . $block_id;
        $legend = $this->legendHtml($series, $facts_total);

        if ($places === []) {
            $map_data_url = $this->frontControllerPrefix() . '%2Fadmin%2Fmap-data';

            return '<div class="alert alert-info m-2">'
                . e('Aucun lieu géolocalisé pour le moment.') . ' '
                . '<a href="' . e($map_data_url) . '">' . e('Renseignez les coordonnées des lieux') . '</a><br>'
                . e('(Latitude & Longitude)')
                . '</div>'
                . '<div class="small text-muted ms-2">' . e($debug) . '</div>'
                . $legend;
        }

        $markers = [];

        foreach ($places as $p) {
            $popup = '<div style="min-width:200px"><strong>' . e($p['name']) . '</strong>'
                . '<ul class="mb-0 ps-3">' . implode('', $p['items'])
                . ($p['count'] > self::MAX_POPUP_ITEMS ? '<li>… +' . ($p['count'] - self::MAX_POPUP_ITEMS) . ' autres</li>' : '')
                . '</ul></div>';

            $markers[] = [
                'lat'   => $p['lat'],
                'lon'   => $p['lon'],
                'color' => $p['color'],
                'r'     => $p['sosa'] ? 5 : 10,
                'fill'  => $p['sosa'] ? 0.95 : 0.45,
                'popup' => $popup,
            ];
        }

        $json = json_encode($markers, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);

        return <<<HTML
<div class="ppds-map-wrapper">
  <div id="{$map_id}" style="height:{$height}px;border-radius:4px;z-index:0;"></div>
  {$legend}
</div>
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
      var m = L.circleMarker([p.lat, p.lon], {
        radius: p.r, weight: 2,
        color: p.color, fillColor: p.color, fillOpacity: p.fill
      });
      m.bindPopup(p.popup, { maxHeight: 220 });
      m.addTo(map);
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
    private function legendHtml(array $series, int $facts_total): string
    {
        if ($series === []) {
            return '';
        }

        $guest = !Auth::check();
        $items = '';

        foreach ($series as $s) {
            if ($guest) {
                // Visiteur : texte non cliquable, avec info-bulle.
                $label = '<span class="ppds-confidential" title="' . e(self::CONFIDENTIAL_MESSAGE) . '">'
                    . e($s['prefix'] . $s['name']) . '</span>';
            } else {
                // Membre connecté : le nom est un lien vers la lignée.
                $label = e($s['prefix']) . '<a href="' . e($s['url']) . '">' . e($s['name']) . '</a>';
            }

            $items .= sprintf(
                '<li class="ppds-legend-item">'
                . '<span class="badge ppds-badge" style="background-color:%s">&nbsp;</span> '
                . '<span class="ppds-label">%s <span class="text-muted">(%d)</span></span></li>',
                e($s['color']),
                $label,
                count($s['people'])
            );
        }

        return '<div class="ppds-legend mt-2">'
            . '<ul class="list-unstyled mb-0">' . $items . '</ul>'
            . '<div>' . sprintf('%d événement(s) géolocalisé(s).', $facts_total) . '</div>'
            . '</div>'
            . '<style>'
            . '.ppds-legend-item{display:flex;align-items:center;gap:.4rem;margin-bottom:.3rem;min-width:0;}'
            . '.ppds-badge{width:12px;height:12px;border:1px solid rgba(0,0,0,.25);padding:0;vertical-align:middle;flex:0 0 auto;}'
            . '.ppds-label{flex:1 1 auto;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:.9rem;}'
            . '.ppds-legend-item a{font-size:.9rem;}'
            . '.ppds-confidential{font-size:.9rem;cursor:help;}'
            . '</style>';
    }
}
