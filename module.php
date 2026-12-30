<?php
/**
 * PPDS - Poupard Personal Data System.
 * Compatible webtrees 2.2.6 (PHP 8.3 ou plus).
 *
 * Module tout-en-un, lecture seule (aucune modification GEDCOM)
 * « PPDS » est AUSSI un THÈME — sélectionnez le comme thème du site.
 * Contient :
 *
 * - Accueil : 
 * -- carte de dispersion géographique (Leaflet),
 * -- nuage de noms cliquable, 
 * -- marquage Sosa,
 * -- fiche personnalisée du visiteur (nom, prénom, année de naissance)
 * -- éventail des ancêtres imprimable.
 * - Pages de lignée : 
 * -- Ancêtres / Descendants imprimables, étoiles de branche (Sosa 8-15)
 * -- lignée directe Sosa colorée.
 * - Fiche individu :
 * -- Onglet « Lignée » sur les fiches individu (membres connectés)
 * -- barre latérale « Numérotation Sosa ».
 * - Menu suplémentaire « ppds » ; membres connectés.
 * -- Renseignements manquants : contrôle des données manquantes de l'arbre
 *   (naissance, décès, mariage, sépulture, médias),
 * -- Annuaire : coordonnées des vivants 
 *   (une ligne par personne ou par couple, liste des vivants à relancer).
 * - Pages guidées : pages HTML en nombre illimité, administrées dans « PPDS — Préférences »,
 *   a placées dans le menu PPDS, le menu horizontal ou le pied de page,
 *   avec visibilité tous / visiteurs / membres / administrateur.
 *
 * Installation : copier le dossier dans modules_v4/ppds/ (module.php + resources/),
 * activer le module, vider le cache, puis régler « PPDS — Préférences » et « Administrer les pages guidées ».
 */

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


// Étend MinimalTheme (et non AbstractModule) : ppds est aussi un THÈME
// (ModuleThemeInterface hérité) — le thème est embarqué,
// aucun module tiers n'est nécessaire.
return new class extends MinimalTheme implements ModuleCustomInterface, ModuleBlockInterface, ModuleTabInterface, ModuleFooterInterface, ModuleGlobalInterface, ModuleMenuInterface, ModuleSidebarInterface, ModuleConfigInterface, RequestHandlerInterface
{
    use ModuleCustomTrait;
    use ModuleBlockTrait;
    use ModuleConfigTrait;
    use ModuleTabTrait;
    use ModuleFooterTrait;
    use ModuleGlobalTrait;
    use ModuleMenuTrait;

    private const string VERSION = '1.1.14';

    private const int MAX_ANCESTORS = 10000;

    private const int MAX_PEOPLE_PER_SERIES = 3000;
    private const int MAX_POPUP_ITEMS = 12;

    /** Au-delà de cet âge, une personne sans décès enregistré est présumée décédée. */
    private const int MAX_LIVING_AGE = 110;

    /** Renseignements manquants : même convention (âge de présomption de décès). */
    private const int PRESUMED_DEAD_AGE = 110;

    /** Renseignements manquants : chemin de l'action (menu + formulaires). */
    private const string ACTION = 'Missing';


    /** Annuaire : chemin de l'action (menu + formulaire). */
    private const string ACTION_ANNUAIRE = 'Annuaire';

    /**
     * Pages guidées.
     * Routes dédiées (même mécanique que les pages de lignée) :
     * /tree/{tree}/ppds-page/{p} pour l'affichage, p = index de page ;
     * /tree/{tree}/ppds-pages-admin pour l'administration (GET + POST).
     */
    private const string ROUTE_PAGE_NAME  = 'ppds-page';
    private const string ROUTE_PAGE_URL   = '/tree/{tree}/ppds-page/{p}';

    private const string ROUTE_PAGES_NAME = 'ppds-pages-admin';
    private const string ROUTE_PAGES_POST_NAME = 'ppds-pages-admin-post';
    private const string ROUTE_PAGES_URL  = '/tree/{tree}/ppds-pages-admin';

    /**
     * Préfixe des préférences des pages guidées : ppds_page_{i}_menu/_title/
     * _body/_placement/_visibility. Nombre de pages illimité (prochain index
     * = max + 1). Numérotez les pages en continuité des anciennes URLs
     * pour que la correspondance fonctionne.
     */
    private const string PREF_PAGE = 'ppds_page_';

    /** Annuaire : les personnes de moins de cet âge ne sont jamais listées. */
    private const int ANNUAIRE_MIN_AGE = 16;

    private const string CONFIDENTIAL_MESSAGE = 'Cette information est réservée aux membres connectés.';

    private const string DEFAULT_MODE = 'both';
    private const int GENERATIONS = 10;
    private const string DEFAULT_HEIGHT = '420';

    /** Nom de la route des pages de lignée. */
    private const string ROUTE_NAME = 'ppds-lignee';
    private const string ROUTE_URL  = '/tree/{tree}/ppds-lignee/{xref}/{type}';

    /** Route du fichier CSS du module (resources/css/ppds-accueil.css). */
    private const string ROUTE_CSS_NAME = 'ppds-css';
    private const string ROUTE_CSS_URL  = '/ppds/ppds-accueil.css';

    /** Route du fichier JS du module (resources/js/ppds-accueil.js). */
    private const string ROUTE_JS_NAME = 'ppds-js';
    private const string ROUTE_JS_URL  = '/ppds/ppds-accueil.js';

    /** Route du formulaire de choix de l'individu par le visiteur.
     * Aura impose un NOM unique par route : GET et POST ont donc deux noms. */
    private const string ROUTE_CHOISIR_NAME      = 'ppds-choisir';
    private const string ROUTE_CHOISIR_POST_NAME = 'ppds-choisir-post';
    private const string ROUTE_CHOISIR_URL       = '/tree/{tree}/ppds-choisir';

    /** Cookie par visiteur : XREF de son individu (30 jours). */
    private const string COOKIE_NAME = 'ppds_indi';
    private const int COOKIE_DAYS    = 30;

    /** Préférence utilisateur : XREF choisi, rattaché au compte membre. */
    private const string PREF_NAME = 'ppds_indi';

    /** Pages de lignée : générations par défaut et plafonds. */
    private const int LIGNEE_GEN_ANCESTORS   = 12;
    private const int LIGNEE_GEN_DESCENDANTS = 10;
    private const int LIGNEE_MAX_PEOPLE      = 4000;

    /** Onglet de la fiche : profondeur réduite. */
    private const int TAB_GEN_ANCESTORS   = 4;
    private const int TAB_GEN_DESCENDANTS = 3;

    /** Style du document imprimé (uniquement la lignée, sans le reste de la page). */
    private const string PRINT_CSS =
        'body{font-family:Georgia,serif;font-size:11pt;color:#000;margin:1.5cm;}'
        . 'a{color:inherit;text-decoration:none;}ol,ul{list-style:none;padding:0;margin:0;}'
        . 'h2{font-size:16pt;}h3{font-size:12pt;border-bottom:1px solid #000;margin:14pt 0 6pt;}h4{font-size:13pt;margin:12pt 0 4pt;}'
        . '.ppds-person{margin-bottom:6pt;padding-left:6pt;border-left:2px solid #999;break-inside:avoid;}'
        . '.ppds-name{font-weight:bold;}'
        . '.ppds-star{margin-right:4pt;}'
        . '.ppds-sosa{display:inline-block;min-width:20pt;margin-right:4pt;padding:0 3pt;border:1px solid #000;font-size:9pt;text-align:center;}'
        . '.ppds-dates,.ppds-union{font-size:10pt;}'
        . '.ppds-union{margin-left:10pt;padding-left:6pt;border-left:1px dotted #666;}'
        . '.ppds-children{margin:2pt 0 2pt 12pt;font-size:10pt;}'
        . '.ppds-years{font-size:9pt;color:#444;}.ppds-seen{font-style:italic;color:#444;}';

    /** Style des pages de lignée (écran + impression). */
    private const string LIGNEE_CSS =
        '.ppds-lignee ol,.ppds-lignee ul{list-style:none;padding-left:0;margin:0;}'
        . '.ppds-gen{margin-bottom:1.5rem;}'
        . '.ppds-gen h3{font-size:1.15rem;border-bottom:2px solid #c2185b;padding-bottom:.25rem;margin:1.2rem 0 .8rem;color:#c2185b;}'
        . '.ppds-person{padding:.5rem .75rem;margin-bottom:.5rem;border-left:3px solid #e8d9c3;background:rgba(0,0,0,.02);}'
        . '.ppds-person .ppds-name{font-weight:bold;font-size:1.05rem;}'
        . '.ppds-source-badge{display:inline-block;vertical-align:middle;margin:.1rem .15rem;padding:.12rem .42rem;border-radius:999px;font-size:.68rem;font-weight:700;letter-spacing:.02em;white-space:nowrap;}'
        . '.ppds-source-yes{color:#176b35;background:#e5f4e9;border:1px solid #9acdaa;}'
        . '.ppds-source-no{color:#766b5f;background:#f3eee7;border:1px solid #d8cbb9;}'
        . '.ppds-source-indicator{display:inline-block;width:1em;margin-right:.28rem;font-size:.82em;line-height:1;text-align:center;vertical-align:.08em;}'
        . '.ppds-source-indicator-yes{color:#218342;}'
        . '.ppds-source-indicator-no{color:#c43d35;}'
        . '.ppds-sosa{display:inline-block;min-width:2.2rem;padding:0 .4rem;margin-right:.4rem;border-radius:4px;background:#c2185b;color:#fff;font-size:.8rem;text-align:center;}'
        . '.ppds-star{margin-right:.35rem;font-size:1.05rem;}'
        . '.ppds-dates,.ppds-union{font-size:.92rem;color:#5d4a3a;margin-top:.15rem;}'
        . '.ppds-union{margin-left:1rem;padding-left:.6rem;border-left:2px dotted #d9c3a5;}'
        . '.ppds-children{margin:.25rem 0 .25rem 1rem;font-size:.92rem;}'
        . '.ppds-years{color:#7a6a55;font-size:.85em;}'
        . '.ppds-seen{color:#7a6a55;font-style:italic;font-size:.9rem;}'
        . '.ppds-toolbar{display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;margin-bottom:1rem;}'
        . '@media print{'
        . 'header,footer,nav,.wt-header-wrapper,.wt-footers,.wt-breadcrumbs,.wt-page-menu,.ppds-noprint{display:none!important;}'
        . 'body{background:#fff!important;color:#000!important;font-size:11pt;}'
        . '.ppds-lignee a{color:inherit!important;text-decoration:none!important;}'
        . '.ppds-person{break-inside:avoid;background:none!important;}'
        . '.ppds-gen h3{break-after:avoid;color:#000!important;border-bottom-color:#000!important;}'
        . '.ppds-star{-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
        . '.ppds-sosa{background:none!important;color:#000!important;border:1px solid #000;}'
        . '}';

    /** Couleurs des séries (cycle si plus de 8). */
    private const array SERIES_COLORS = [
        '#e68019', // orange
        '#2a9d8f', // turquoise
        '#8e44ad', // violet
        '#e377c2', // rose
        '#2a6fb0', // bleu
        '#7a9a01', // vert olive
        '#8d5524', // brun
        '#c9a400', // or
    ];

    private const string SOSA_COLOR = '#b02a37';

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

        $key = $tree->id();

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

    public function title(): string
    {
        return '⌂ PPDS';
    }

    /** Erreurs éventuelles du boot (affichées à l'administrateur). */
    private const string BOOT_ERROR_SETTING = 'ppds_boot_error';

    /**
     * Enregistre les routes des pages de lignée et du choix d'individu,
     * ainsi que l'espace de noms des vues (page « Renseignements manquants »).
     *
     * SANS GARDE d'appel unique : boot() peut être appelé plusieurs fois par
     * requête (ppds est aussi le thème du site). Chaque tentative essaie
     * TOUT enregistrer ; les doublons (RouteAlreadyExists) sont ignorés, les
     * autres erreurs mémorisées pour l'administrateur. Une tentative trop
     * précoce (table de routage pas encore installée par LoadRoutes) est
     * sans effet et sera compensée par la suivante.
     */
    public function boot(): void
    {
        // Le namespace des vues ne dépend PAS du routeur : toujours tenté,
        // même si la table de routage n'est pas encore installée.
        try {
            View::registerNamespace($this->name(), $this->resourcesFolder() . 'views/');
        } catch (\Throwable $e) {
            $namespace_error = 'namespace des vues : ' . $e->getMessage();
        }

        try {
            $routes = Registry::routeFactory()->routeMap();
        } catch (\Throwable) {
            // Table de routage pas encore installée (appel trop précoce) :
            // sans effet, une tentative ultérieure s'en chargera.
            $routes = null;
        }

        // Le premier argument de Aura Router est un NOM DE ROUTE unique.
        // Le troisième argument désigne le gestionnaire : ici l'instance du module ($this).
        $registrations = $routes === null ? [] : [
            'route lignée' => fn (): bool => $routes->get(self::ROUTE_NAME, self::ROUTE_URL, $this) !== null,
            'route choisir (GET)' => fn (): bool => $routes->get(self::ROUTE_CHOISIR_NAME, self::ROUTE_CHOISIR_URL, $this) !== null,
            'route choisir (POST)' => fn (): bool => $routes->post(self::ROUTE_CHOISIR_POST_NAME, self::ROUTE_CHOISIR_URL, $this) !== null,
            'route css' => fn (): bool => $routes->get(self::ROUTE_CSS_NAME, self::ROUTE_CSS_URL, $this) !== null,
            'route js' => fn (): bool => $routes->get(self::ROUTE_JS_NAME, self::ROUTE_JS_URL, $this) !== null,
            'route css du thème' => fn (): bool => $routes->get(self::ROUTE_FW_CSS_NAME, self::ROUTE_FW_CSS_URL, $this) !== null,
            // Correspondance des anciennes URLs numérotées (les copies du
            // module tiers peuvent être supprimées) : /tree/{tree}/<ancien
            // préfixe>-N/{slug} → redirection vers la page guidée ppds n° N
            // (le motif d'URL d'origine est conservé ci-dessous pour que les
            // anciens liens et favoris restent valides).
            'route héritage pages numérotées' => fn (): bool => $routes->get('ppds-legacy-simple-menu', '/tree/{tree}/jc-simple-menu-{n}/{slug}', $this) !== null,
            // Pages guidées : affichage + administration.
            'route page guidée' => fn (): bool => $routes->get(self::ROUTE_PAGE_NAME, self::ROUTE_PAGE_URL, $this) !== null,
            'route administration pages' => fn (): bool => $routes->get(self::ROUTE_PAGES_NAME, self::ROUTE_PAGES_URL, $this) !== null,
            'route administration pages (POST)' => fn (): bool => $routes->post(self::ROUTE_PAGES_POST_NAME, self::ROUTE_PAGES_URL, $this) !== null,
        ];

        $errors = isset($namespace_error) ? [$namespace_error] : [];
        foreach ($registrations as $label => $registration) {
            try {
                $registration();
            } catch (\Throwable $e) {
                // Déjà enregistré (double boot) : ce n'est pas une erreur.
                if (str_contains($e->getMessage(), 'already exist')) {
                    continue;
                }

                $errors[] = $label . ' : ' . $e->getMessage();
            }
        }

        try {
            if ($errors === []) {
                DB::table('module_setting')
                    ->where('module_name', $this->name())
                    ->where('setting_name', self::BOOT_ERROR_SETTING)
                    ->delete();
            } else {
                DB::table('module_setting')->updateOrInsert(
                    ['module_name' => $this->name(), 'setting_name' => self::BOOT_ERROR_SETTING],
                    ['setting_value' => implode(' | ', $errors)],
                );
            }
        } catch (\Throwable) {
            // La mémorisation ne doit jamais faire planter le boot.
        }
    }

    /**
     * Où ce module stocke ses ressources (vues).
     */
    /* ---------------------------------------------------------------------
     * THÈME INTÉGRÉ — feuilles de style sous licence GPL-3.0
     * (les styles proviennent d'un thème tiers archivé, fourni sous
     * licence GPL-3.0 et embarqué ici). ppds étend MinimalTheme : les vues
     * sont celles du thème minimal du cœur de webtrees, habillées par les
     * feuilles de style ci-dessous (base + palette Sepia, seule active).
     * ------------------------------------------------------------------ */

    private const string ROUTE_FW_CSS_NAME = 'ppds-fw-css';
    private const string ROUTE_FW_CSS_URL  = '/ppds-fw-css';

    private const string FW_PALETTE_DEFAULT = 'sepia';

    /**
     * Feuilles de style du site : minimal (cœur) + base du thème +
     * la palette choisie. Le paramètre &v= invalide le cache navigateur.
     * URL explicite (index.php?route=...) : ne dépend pas de la résolution
     * des routes par nom, qui a échoué en production (RouteNotFound).
     */
    public function stylesheets(): array
    {
        $fw = $this->frontControllerPrefix() . rawurlencode(self::ROUTE_FW_CSS_URL);

        return array_merge(parent::stylesheets(), [
            $fw . '&f=base&v=' . self::VERSION,
            $fw . '&f=' . rawurlencode($this->fwPalette()) . '&v=' . self::VERSION,
        ]);
    }

    /**
     * Bootstrap 5.3 ne connaît pas [data-bs-theme=auto] : palette Sepia
     * seule active, donc schéma clair.
     */
    public function bootstrapColorScheme(): string
    {
        return 'light';
    }

    /**
     * Menu d'en-tête : items du thème minimal, SANS sélecteur de palette
     * (une seule palette active : sepia).
     *
     * @param Tree|null $tree
     *
     * @return array<Menu>
     */
    public function userMenu(Tree|null $tree): array
    {
        return parent::userMenu($tree);
    }

    /**
     * Changement de palette (POST depuis le menu, data-wt-post-url).
     */
    public function postPaletteAction(ServerRequestInterface $request): ResponseInterface
    {
        $user    = Validator::attributes($request)->user();
        $palette = Validator::queryParams($request)->isInArrayKeys($this->fwPalettes())->string('palette');

        $user->setPreference('fa-palette', $palette);

        // Le choix d'un admin devient le défaut du site (visiteurs inclus).
        if (Auth::isAdmin($user)) {
            Site::setPreference('FA_DEFAULT_PALETTE', $palette);
        }

        Session::put('fa-palette', $palette);

        return response();
    }

    /**
     * Palettes actives : sepia SEULE (choix utilisateur). Une préférence
     * personnelle ou un réglage de site antérieur retombe automatiquement
     * sur sepia.
     *
     * @return array<string,string>
     */
    private function fwPalettes(): array
    {
        return [
            'sepia' => 'Sepia',
        ];
    }

    private function fwPalette(): string
    {
        // Connecté : préférence personnelle.
        $palette = Auth::user()->getPreference('fa-palette');

        // Sinon : choix fait plus tôt dans la session.
        if ($palette === '') {
            $palette = Session::get('fa-palette');
            $palette = is_string($palette) ? $palette : '';
        }

        // Sinon : réglage par défaut du site.
        if ($palette === '') {
            $palette = (string) Site::getPreference('FA_DEFAULT_PALETTE', self::FW_PALETTE_DEFAULT);
        }

        return isset($this->fwPalettes()[$palette]) ? $palette : self::FW_PALETTE_DEFAULT;
    }

    private const string FW_CSS_BASE = <<<'FWCSS'
/* ═══════════════════════════════════════════════════════════════
   Base structurelle du thème (GPL-3.0, © Thomas Bugge)
   Chargée après minimal.min.css et avant palette-<nom>.css.
   Toutes les couleurs viennent des variables --fa-* des palettes.
   ═══════════════════════════════════════════════════════════════ */

/* ── Bootstrap-Mapping : variables palette → Bootstrap 5.3 ── */

:root,
[data-bs-theme] {
  --bs-body-bg: var(--fa-bg);
  --bs-body-color: var(--fa-fg);
  --bs-secondary-color: var(--fa-muted);
  --bs-tertiary-bg: var(--fa-table-head-bg);
  --bs-secondary-bg: var(--fa-border);
  --bs-border-color: var(--fa-border);
  --bs-link-color: var(--fa-link);
  --bs-link-hover-color: var(--fa-link-hover);
  --bs-link-color-rgb: var(--fa-link-rgb, 46, 117, 182);
  --bs-link-hover-color-rgb: var(--fa-link-hover-rgb, 30, 58, 95);
  --bs-emphasis-color: var(--fa-fg);
  --bs-heading-color: var(--fa-primary);
}

body.wt-global {
  background: var(--fa-bg);
  color: var(--fa-fg);
  font-family: var(--fa-font-body);
}

h1, h2, h3, h4, h5,
.wt-site-title,
.wt-page-title {
  font-family: var(--fa-font-heading);
  color: var(--fa-primary);
}

.wt-page-title {
  border-bottom: 2px solid var(--fa-accent);
  padding-bottom: .35rem;
  margin-bottom: 1rem;
}

.text-muted, .form-text {
  color: var(--fa-muted) !important;
}

/* ── Header : surface principale avec ligne d'accent ── */

[dir] .wt-header-wrapper {
  background: var(--fa-header-bg);
  box-shadow: var(--fa-shadow);
  position: relative;
}

[dir] .wt-header-wrapper::after {
  content: "";
  position: absolute;
  bottom: 0;
  left: 0;
  right: 0;
  height: 2px;
  background: linear-gradient(90deg, var(--fa-accent), var(--fa-accent-lt), var(--fa-accent));
}

.wt-site-logo {
  display: flex;
  flex: 0 0 auto;
  order: 0;
  align-items: center;
  padding: .35rem .5rem .35rem 0;
}

.wt-site-logo::after {
  content: var(--fa-logo-url);
  display: block;
  width: 242px;
  height: 50px;
}

.wt-site-title {
  color: var(--fa-header-fg);
  font-size: 1.4rem;
  align-self: center;
}

.wt-header-wrapper .nav-link {
  color: var(--fa-header-fg-muted);
}

.wt-header-wrapper .nav-link:hover,
.wt-header-wrapper .nav-link:focus,
.wt-header-wrapper .nav-link.active,
.wt-header-wrapper .dropdown-toggle.show {
  color: var(--fa-header-fg);
}

.wt-header-wrapper .wt-user-menu .nav-link,
.wt-header-wrapper .wt-secondary-navigation .nav-link {
  color: var(--fa-header-fg-muted);
}

.wt-genealogy-menu .nav-link.active {
  border-bottom: 2px solid var(--fa-accent);
}

.wt-header-search-field {
  background: var(--fa-input-bg);
  border-color: var(--fa-input-border);
  color: var(--fa-fg);
}

/* ── Liens ── */

a {
  color: var(--fa-link);
  text-decoration: none;
}

a:hover, a:focus {
  color: var(--fa-link-hover);
}

/* ── Boutons ── */

.btn-primary {
  --bs-btn-bg: var(--fa-btn-bg);
  --bs-btn-color: var(--fa-btn-fg);
  --bs-btn-border-color: var(--fa-btn-bg);
  --bs-btn-hover-bg: var(--fa-btn-hover-bg);
  --bs-btn-hover-color: var(--fa-btn-fg);
  --bs-btn-hover-border-color: var(--fa-btn-hover-bg);
  --bs-btn-active-bg: var(--fa-btn-hover-bg);
  --bs-btn-active-color: var(--fa-btn-fg);
  --bs-btn-active-border-color: var(--fa-btn-hover-bg);
  --bs-btn-disabled-bg: var(--fa-muted);
  --bs-btn-disabled-border-color: var(--fa-muted);
  --bs-btn-disabled-color: var(--fa-card);
}

.btn-outline-secondary {
  --bs-btn-color: var(--fa-fg);
  --bs-btn-border-color: var(--fa-input-border);
  --bs-btn-hover-bg: var(--fa-table-head-bg);
  --bs-btn-hover-color: var(--fa-fg);
  --bs-btn-hover-border-color: var(--fa-input-border);
}

.btn-link {
  --bs-btn-color: var(--fa-link);
  --bs-btn-hover-color: var(--fa-link-hover);
}

/* ── Formulaires (préfixe [dir] requis : vendor.min.css est
      pré-traité RTL et gagne la spécificité 0-2-0) ── */

[dir] .form-control,
[dir] .form-select {
  background-color: var(--fa-input-bg);
  border-color: var(--fa-input-border);
  color: var(--fa-fg);
}

[dir] .form-control:focus,
[dir] .form-select:focus {
  background-color: var(--fa-input-bg);
  border-color: var(--fa-link);
  color: var(--fa-fg);
  box-shadow: 0 0 0 .25rem var(--fa-focus-ring);
}

.form-control::placeholder {
  color: var(--fa-muted);
}

[dir] .form-check-input:checked {
  background-color: var(--fa-btn-bg);
  border-color: var(--fa-btn-bg);
}

[dir] .input-group-text {
  background-color: var(--fa-table-head-bg);
  border-color: var(--fa-input-border);
  color: var(--fa-fg);
}

/* ── Cartes, blocs ── */

.card {
  --bs-card-bg: var(--fa-card);
  --bs-card-border-color: var(--fa-border);
  --bs-card-cap-bg: var(--fa-table-head-bg);
}

[dir] .card-header {
  font-family: var(--fa-font-heading);
  color: var(--fa-primary);
  border-bottom: 1px solid var(--fa-border);
}

.wt-block {
  border-color: var(--fa-border);
}

.wt-side-blocks .card + .card {
  margin-top: 1rem;
}

/* ── Tableaux (listes, DataTables) ── */

.table {
  --bs-table-bg: var(--fa-card);
  --bs-table-color: var(--fa-fg);
  --bs-table-border-color: var(--fa-border);
  --bs-table-striped-bg: var(--fa-table-stripe);
  --bs-table-striped-color: var(--fa-fg);
  --bs-table-hover-bg: var(--fa-table-hover);
  --bs-table-hover-color: var(--fa-fg);
}

.table > thead {
  font-family: var(--fa-font-heading);
}

.table > thead > tr > th,
.table > thead > tr > td {
  --bs-table-bg: var(--fa-table-head-bg);
  color: var(--fa-primary);
  border-bottom: 2px solid var(--fa-accent);
}

.page-item.active .page-link {
  background-color: var(--fa-btn-bg);
  border-color: var(--fa-btn-bg);
  color: var(--fa-btn-fg);
}

[dir] .page-link {
  color: var(--fa-link);
  background-color: var(--fa-card);
  border-color: var(--fa-border);
}

[dir] .page-link:hover {
  color: var(--fa-link-hover);
  background-color: var(--fa-table-head-bg);
}

/* ── Tables de faits (fiches personne / famille) ── */

.wt-facts-table {
  border-color: var(--fa-border);
}

.wt-facts-table th { background: var(--fa-table-head-bg); }
.wt-facts-table td { background: var(--fa-card); }

.table.wt-facts-table th {
  --bs-table-bg: var(--fa-table-head-bg);
  color: var(--fa-primary);
  font-family: var(--fa-font-heading);
  font-weight: normal;
  border-color: var(--fa-border);
}

.table.wt-facts-table td {
  --bs-table-bg: var(--fa-card);
  border-color: var(--fa-border);
}

.wt-page-options-label {
  background: var(--fa-table-head-bg);
  color: var(--fa-primary);
  border-color: var(--fa-border);
}

.wt-page-options-value {
  background: var(--fa-card);
  border-color: var(--fa-border);
}

/* ── Onglets (fiche individu) ── */

.nav-tabs {
  --bs-nav-tabs-border-color: var(--fa-border);
  --bs-nav-tabs-link-active-bg: var(--fa-card);
  --bs-nav-tabs-link-active-color: var(--fa-primary);
  --bs-nav-tabs-link-active-border-color: var(--fa-border) var(--fa-border) var(--fa-card);
  --bs-nav-tabs-link-hover-border-color: var(--fa-border) var(--fa-border) var(--fa-border);
}

.nav-tabs .nav-link {
  color: var(--fa-link);
}

.nav-tabs .nav-link.active {
  border-top: 2px solid var(--fa-accent);
}

/* ── Menus déroulants & modales ── */

.dropdown-menu {
  --bs-dropdown-bg: var(--fa-card);
  --bs-dropdown-color: var(--fa-fg);
  --bs-dropdown-link-color: var(--fa-fg);
  --bs-dropdown-link-hover-bg: var(--fa-table-head-bg);
  --bs-dropdown-link-hover-color: var(--fa-fg);
  --bs-dropdown-link-active-bg: var(--fa-btn-bg);
  --bs-dropdown-link-active-color: var(--fa-btn-fg);
  --bs-dropdown-border-color: var(--fa-border);
}

[dir] .modal-content {
  background-color: var(--fa-card);
  color: var(--fa-fg);
  border-color: var(--fa-border);
}

.modal-header {
  border-bottom-color: var(--fa-border);
}

.modal-footer {
  border-top-color: var(--fa-border);
}

/* ── Diagrammes : boîtes & lignes de liaison ── */

:root,
[data-bs-theme] {
  --sex-m-bg: var(--fa-sex-m-bg);
  --sex-f-bg: var(--fa-sex-f-bg);
  --sex-u-bg: var(--fa-sex-u-bg);
  --sex-x-bg: var(--fa-sex-x-bg);

  --sex-m-fg: var(--fa-sex-m);
  --sex-f-fg: var(--fa-sex-f);
  --sex-u-fg: var(--fa-sex-u);
  --sex-x-fg: var(--fa-sex-x);

  --chart-line: solid var(--fa-chart-line) var(--bs-border-width);

  --fa-chart-box-font-size: .75rem;
}

.wt-chart-box {
  background: var(--fa-chart-box-bg);
  color: var(--fa-fg);
  font-size: var(--fa-chart-box-font-size);
}

[dir] .wt-facts-table .wt-sex-m > td {
  --bs-table-bg: var(--sex-m-bg);
  background-color: var(--sex-m-bg);
  border: thin solid var(--sex-m-fg);
}

[dir] .wt-facts-table .wt-sex-f > td {
  --bs-table-bg: var(--sex-f-bg);
  background-color: var(--sex-f-bg);
  border: thin solid var(--sex-f-fg);
}

[dir] .wt-facts-table .wt-sex-u > td {
  --bs-table-bg: var(--sex-u-bg);
  background-color: var(--sex-u-bg);
  border: thin solid var(--sex-u-fg);
}

[dir] .wt-facts-table .wt-sex-x > td {
  --bs-table-bg: var(--sex-x-bg);
  background-color: var(--sex-x-bg);
  border: thin solid var(--sex-x-fg);
}

.wt-facts-table :is(.wt-sex-m, .wt-sex-f, .wt-sex-u, .wt-sex-x) > td a {
  color: var(--fa-primary);
}

.wt-facts-table :is(.wt-sex-m, .wt-sex-f, .wt-sex-u, .wt-sex-x) > td a:hover {
  color: var(--fa-link-hover);
  text-decoration: underline;
}

.wt-chart-box-name {
  color: var(--fa-primary);
  font-family: var(--fa-font-heading);
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
  overflow: hidden;
}

.wt-chart-pedigree-up .wt-chart-box-name,
.wt-chart-pedigree-down .wt-chart-box-name {
  -webkit-line-clamp: 4;
  line-clamp: 4;
}

.wt-chart-box-fact > div {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
  overflow: hidden;
}

.wt-chart-box-facts {
  max-height: 4em;
  overflow: hidden;
}

.wt-chart-pedigree-up .wt-chart-box-facts,
.wt-chart-pedigree-down .wt-chart-box-facts {
  max-height: 6em;
}

.wt-chart-box-lifespan {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.wt-icon-sex-m { color: var(--fa-sex-m); }
.wt-icon-sex-f { color: var(--fa-sex-f); }
.wt-icon-sex-u { color: var(--fa-sex-u); }
.wt-icon-sex-x { color: var(--fa-sex-x); }

/* ── Badges, surlignages ── */

.badge.bg-secondary {
  background-color: var(--fa-muted) !important;
}

.wt-new {
  outline-color: var(--fa-accent);
}

.wt-old {
  outline-color: var(--fa-muted);
}

/* ── Pied de page ── */

.wt-footers {
  color: var(--fa-muted);
  border-top: 1px solid var(--fa-border);
  padding-top: .75rem;
  margin-top: 1.5rem;
}

.wt-footers a {
  color: var(--fa-muted);
  text-decoration: underline;
}

/* ── Visibilité du focus (clavier) ── */

a:focus-visible,
button:focus-visible,
.nav-link:focus-visible {
  outline: 2px solid var(--fa-accent);
  outline-offset: 2px;
}

/* ── Mobile (WebView de l'application Android) ── */

@media (max-width: 576px) {
  .wt-site-logo::after {
    width: 170px;
    height: 35px;
    content: var(--fa-logo-url);
    transform: scale(.72);
    transform-origin: left center;
  }

  .wt-page-title {
    font-size: 1.35rem;
  }

  .wt-facts-table th {
    width: 35%;
  }
}

/* ── Icônes du menu principal : style trait, colorées par masque
      SVG (--fa-header-accent) ── */

.wt-genealogy-menu .menu-tree > .nav-link::before,
.wt-genealogy-menu .menu-chart > .nav-link::before,
.wt-genealogy-menu .menu-list > .nav-link::before,
.wt-genealogy-menu .menu-calendar > .nav-link::before,
.wt-genealogy-menu .menu-report > .nav-link::before,
.wt-genealogy-menu .menu-search > .nav-link::before,
.wt-genealogy-menu .menu-clippings > .nav-link::before {
  content: "" !important;
  display: inline-block;
  flex: 0 0 auto;
  width: 20px;
  height: 20px;
  margin-right: .4rem;
  vertical-align: -.3em;
  background-color: var(--fa-header-accent);
  -webkit-mask: var(--fa-menu-icon) center / contain no-repeat;
  mask: var(--fa-menu-icon) center / contain no-repeat;
}

.wt-genealogy-menu .menu-tree > .nav-link { --fa-menu-icon: url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20stroke%3D%22%23000%22%20stroke-width%3D%221.7%22%3E%3Cpath%20d%3D%22M12%2020v-6%22%20stroke-linecap%3D%22round%22%2F%3E%3Cpath%20d%3D%22M12%2014c0-3-5-1.5-5-4.5%22%20fill%3D%22none%22%20stroke-linecap%3D%22round%22%2F%3E%3Cpath%20d%3D%22M12%2014c0-3%205-1.5%205-4.5%22%20fill%3D%22none%22%20stroke-linecap%3D%22round%22%2F%3E%3Ccircle%20cx%3D%227%22%20cy%3D%228%22%20r%3D%221.9%22%20stroke%3D%22none%22%20fill%3D%22%23000%22%2F%3E%3Ccircle%20cx%3D%2217%22%20cy%3D%228%22%20r%3D%221.9%22%20stroke%3D%22none%22%20fill%3D%22%23000%22%2F%3E%3Ccircle%20cx%3D%2212%22%20cy%3D%225%22%20r%3D%221.9%22%20stroke%3D%22none%22%20fill%3D%22%23000%22%2F%3E%3Ccircle%20cx%3D%2212%22%20cy%3D%2221%22%20r%3D%221.6%22%20stroke%3D%22none%22%20fill%3D%22%23000%22%2F%3E%3C%2Fsvg%3E"); }
.wt-genealogy-menu .menu-chart > .nav-link { --fa-menu-icon: url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20stroke%3D%22%23000%22%20stroke-width%3D%221.7%22%3E%3Crect%20x%3D%222%22%20y%3D%229%22%20width%3D%227%22%20height%3D%226%22%20rx%3D%221%22%20fill%3D%22none%22%2F%3E%3Crect%20x%3D%2215%22%20y%3D%222.5%22%20width%3D%227%22%20height%3D%226%22%20rx%3D%221%22%20fill%3D%22none%22%2F%3E%3Crect%20x%3D%2215%22%20y%3D%2215.5%22%20width%3D%227%22%20height%3D%226%22%20rx%3D%221%22%20fill%3D%22none%22%2F%3E%3Cpath%20d%3D%22M9%2012h3M12%2012V5.5h3M12%2012v6.5h3%22%20fill%3D%22none%22%2F%3E%3C%2Fsvg%3E"); }
.wt-genealogy-menu .menu-list > .nav-link { --fa-menu-icon: url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20stroke%3D%22%23000%22%20stroke-width%3D%221.7%22%3E%3Ccircle%20cx%3D%224.5%22%20cy%3D%226%22%20r%3D%221.5%22%20stroke%3D%22none%22%20fill%3D%22%23000%22%2F%3E%3Ccircle%20cx%3D%224.5%22%20cy%3D%2212%22%20r%3D%221.5%22%20stroke%3D%22none%22%20fill%3D%22%23000%22%2F%3E%3Ccircle%20cx%3D%224.5%22%20cy%3D%2218%22%20r%3D%221.5%22%20stroke%3D%22none%22%20fill%3D%22%23000%22%2F%3E%3Cpath%20d%3D%22M9%206h11M9%2012h11M9%2018h11%22%20stroke-linecap%3D%22round%22%2F%3E%3C%2Fsvg%3E"); }
.wt-genealogy-menu .menu-calendar > .nav-link { --fa-menu-icon: url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20stroke%3D%22%23000%22%20stroke-width%3D%221.7%22%3E%3Crect%20x%3D%223%22%20y%3D%225%22%20width%3D%2218%22%20height%3D%2216%22%20rx%3D%222%22%20fill%3D%22none%22%2F%3E%3Cpath%20d%3D%22M3%2010h18M8%202.5V7M16%202.5V7%22%20stroke-linecap%3D%22round%22%2F%3E%3C%2Fsvg%3E"); }
.wt-genealogy-menu .menu-report > .nav-link { --fa-menu-icon: url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20stroke%3D%22%23000%22%20stroke-width%3D%221.7%22%3E%3Cpath%20d%3D%22M6%202.5h8.5L19%207v14.5H6z%22%20fill%3D%22none%22%20stroke-linejoin%3D%22round%22%2F%3E%3Cpath%20d%3D%22M14.5%202.5V7H19%22%20fill%3D%22none%22%20stroke-linejoin%3D%22round%22%2F%3E%3Cpath%20d%3D%22M9%2012h6.5M9%2016h6.5%22%20fill%3D%22none%22%2F%3E%3C%2Fsvg%3E"); }
.wt-genealogy-menu .menu-search > .nav-link { --fa-menu-icon: url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20stroke%3D%22%23000%22%20stroke-width%3D%221.7%22%3E%3Ccircle%20cx%3D%2210.5%22%20cy%3D%2210.5%22%20r%3D%226.2%22%20fill%3D%22none%22%2F%3E%3Cpath%20d%3D%22M15.2%2015.2%2021%2021%22%20stroke-linecap%3D%22round%22%2F%3E%3C%2Fsvg%3E"); }
.wt-genealogy-menu .menu-clippings > .nav-link { --fa-menu-icon: url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20stroke%3D%22%23000%22%20stroke-width%3D%221.7%22%3E%3Cpath%20d%3D%22M5%208.5h14l-1.4%2012a1.5%201.5%200%200%201-1.5%201.3H7.9a1.5%201.5%200%200%201-1.5-1.3z%22%20fill%3D%22none%22%20stroke-linejoin%3D%22round%22%2F%3E%3Cpath%20d%3D%22M9%208.5V6a3%203%200%200%201%206%200v2.5%22%20fill%3D%22none%22%20stroke-linecap%3D%22round%22%2F%3E%3C%2Fsvg%3E"); }

FWCSS;

    private const string FW_CSS_SEPIA = <<<'FWSEPIA'
/* ═══════════════════════════════════════════════════════════════
   Palette « Sepia » (GPL-3.0, © Thomas Bugge)
   Optique livre d'histoire locale : papier, brun sépia, bronze.
   En-tête clair (parchemin). Feuille d'impression noir et blanc.
   ═══════════════════════════════════════════════════════════════ */

:root {
  --fa-font-heading: Georgia, "Times New Roman", serif;
  --fa-font-body:    Georgia, "Times New Roman", serif;

  --fa-bg:      #eee1c2;
  --fa-fg:      #3a2f24;
  --fa-muted:   #6e5c46;
  --fa-card:    #f8f0d9;
  --fa-border:  #d6c69f;

  --fa-primary:   #5b4632;
  --fa-accent:    #8b5e34;
  --fa-accent-lt: #a97b4c;

  --fa-link:       #8a4a1f;
  --fa-link-hover: #5b4632;
  --fa-link-rgb: 138, 74, 31;
  --fa-link-hover-rgb: 91, 70, 50;

  --fa-header-bg:       #ece1cc;
  --fa-header-fg:       #3a2f24;
  --fa-header-fg-muted: rgba(58, 47, 36, .65);
  --fa-header-accent:   #8b5e34;
  --fa-logo-url: url("data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22242%22 height=%2250%22 viewBox=%220 0 242 50%22 role=%22img%22 aria-label=%22webtrees%22%3E%3Cg%3E%3Ccircle cx=%2225%22 cy=%2225%22 r=%2222.5%22 fill=%22none%22 stroke=%22%238b5e34%22 stroke-width=%221.6%22/%3E%3Ccircle cx=%2225%22 cy=%2225%22 r=%2219.5%22 fill=%22none%22 stroke=%22%238b5e34%22 stroke-width=%220.6%22 opacity=%220.6%22/%3E%3Cg stroke=%22%233a2f24%22 stroke-width=%221.6%22 stroke-linecap=%22round%22 fill=%22none%22%3E%3Cpath d=%22M25 35.5 C25 32 18.5 33.5 18.5 31%22/%3E%3Cpath d=%22M25 35.5 C25 32 31.5 33.5 31.5 31%22/%3E%3Cpath d=%22M18.5 26.5 C18.5 23.5 12.5 25 12.5 22%22/%3E%3Cpath d=%22M18.5 26.5 C18.5 23.5 22.5 25 22.5 22%22/%3E%3Cpath d=%22M31.5 26.5 C31.5 23.5 27.5 25 27.5 22%22/%3E%3Cpath d=%22M31.5 26.5 C31.5 23.5 37.5 25 37.5 22%22/%3E%3C/g%3E%3Ccircle cx=%2225%22 cy=%2238%22 r=%223%22 fill=%22%238b5e34%22/%3E%3Ccircle cx=%2218.5%22 cy=%2228.5%22 r=%222.5%22 fill=%22%233a2f24%22/%3E%3Ccircle cx=%2231.5%22 cy=%2228.5%22 r=%222.5%22 fill=%22%233a2f24%22/%3E%3Ccircle cx=%2212.5%22 cy=%2219.8%22 r=%222.1%22 fill=%22%233a2f24%22/%3E%3Ccircle cx=%2222.5%22 cy=%2219.8%22 r=%222.1%22 fill=%22%233a2f24%22/%3E%3Ccircle cx=%2227.5%22 cy=%2219.8%22 r=%222.1%22 fill=%22%233a2f24%22/%3E%3Ccircle cx=%2237.5%22 cy=%2219.8%22 r=%222.1%22 fill=%22%233a2f24%22/%3E%3C/g%3E%3Ctext x=%2258%22 y=%2232%22 font-family=%22Georgia, 'Times New Roman', serif%22 font-size=%2227%22 letter-spacing=%220.5%22 fill=%22%233a2f24%22%3Eweb%3Ctspan fill=%22%238b5e34%22%3Etrees%3C/tspan%3E%3C/text%3E%3Crect x=%2259%22 y=%2239%22 width=%22158%22 height=%221.1%22 fill=%22%238b5e34%22 opacity=%220.8%22/%3E%3C/svg%3E");

  --fa-table-head-bg: #e3d2ac;
  --fa-table-stripe:  rgba(91, 70, 50, .045);
  --fa-table-hover:   rgba(139, 94, 52, .12);

  --fa-input-bg:     #faf3df;
  --fa-input-border: #c9b899;
  --fa-focus-ring:   rgba(139, 94, 52, .35);

  --fa-btn-bg:       #5b4632;
  --fa-btn-fg:       #eee1c2;
  --fa-btn-hover-bg: #7a5c3e;

  --fa-sex-m: #8fa3b5;
  --fa-sex-f: #c49aa0;
  --fa-sex-u: #a4ad8e;
  --fa-sex-x: #b8a184;
  --fa-sex-m-bg: #e9e5d4;
  --fa-sex-f-bg: #f1e4d1;
  --fa-sex-u-bg: #eee8d0;
  --fa-sex-x-bg: #f0e7cf;

  --fa-chart-line:   #a89a86;
  --fa-chart-box-bg: #f8f0d9;

  --fa-shadow: 0 2px 10px rgba(58, 47, 36, .18);
}

/* Impression : page de livre classique, noir sur blanc. */

@media print {
  :root {
    --fa-bg:   #ffffff;
    --fa-card: #ffffff;
    --fa-fg:   #000000;
  }

  body.wt-global {
    background: #ffffff !important;
    color: #000000 !important;
  }

  .wt-header-wrapper,
  .wt-primary-navigation,
  .wt-secondary-navigation {
    display: none !important;
  }

  a,
  a:visited {
    color: #000000 !important;
    text-decoration: none !important;
  }
}
FWSEPIA;

    public function resourcesFolder(): string
    {
        return __DIR__ . '/resources/';
    }


    /* ---------------------------------------------------------------------
     * PAGE « PPDS — Préférences » (Administration → Tous les modules)
     * Présentation du module + lien vers l'administration des pages guidées.
     * ------------------------------------------------------------------ */

    /**
     * Affichage de la page de préférences (admin seulement).
     */
    public function getAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        // Diagnostic temporaire : visible uniquement dans la page de
        // configuration administrateur. Il permet de contrôler le contexte
        // réel du contrôleur frontal et les erreurs d'enregistrement des routes.
        $boot_error = '';
        try {
            $stored_boot_error = DB::table('module_setting')
                ->where('module_name', $this->name())
                ->where('setting_name', self::BOOT_ERROR_SETTING)
                ->value('setting_value');
            $boot_error = is_string($stored_boot_error) ? $stored_boot_error : '';
        } catch (\Throwable $exception) {
            $boot_error = 'Lecture du diagnostic impossible : ' . $exception->getMessage();
        }

        $pages_admin_url = $this->ppdsUrl(self::ROUTE_PAGES_URL, ['tree' => $tree->name()]);

        $this->layout = 'layouts/administration';

        return $this->viewResponse($this->name() . '::config', [
            'title'                  => $this->title(),
            'tree'                   => $tree,
            'pages_admin_url'        => $pages_admin_url,
            'ppds_diag_script_name'  => (string) ($_SERVER['SCRIPT_NAME'] ?? '(non défini)'),
            'ppds_diag_base_path'    => $this->webtreesBasePath(),
            'ppds_diag_route'        => self::ROUTE_PAGES_URL,
            'ppds_diag_boot_error'   => $boot_error,
        ]);
    }

    /**
     * Aucun réglage global à enregistrer : retour à la liste des pages guidées.
     */
    public function postAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        return redirect($this->ppdsUrl(self::ROUTE_PAGES_URL, ['tree' => $tree->name()]));
    }

    /* ---------------------------------------------------------------------
     * RENSEIGNEMENTS MANQUANTS (ex-module custom-missingdata, absorbé v0.8.0)
     * ------------------------------------------------------------------ */

    /**
     * Entrée de menu, uniquement pour les visiteurs connectés.
     */
    /**
     * ppds est-il le thème actif de la requête ? (UseTheme installe le
     * thème courant dans le conteneur.)
     */
    private function isActiveTheme(): bool
    {
        try {
            return Registry::container()->get(ModuleThemeInterface::class) === $this;
        } catch (\Throwable) {
            return false;
        }
    }

    public function getMenu(Tree $tree): Menu|null
    {
        // Le menu « PPDS » n'apparaît QUE quand ppds est le thème actif
        // (choix utilisateur) : avec un autre thème (webtrees par
        // défaut…), le thème générique listerait quand même les menus des
        // modules — on se retire silencieusement.
        if (!$this->isActiveTheme()) {
            return null;
        }

        // Pages guidées publiées dans le menu.
        // NB : webtrees n'autorise qu'UN item de premier niveau par module,
        // donc les pages se placent dans le menu déroulant « PPDS », ou
        // n'ont pas d'item du tout (placement « none », lien direct).
        $page_items = [];
        foreach ($this->pagesList() as $page) {
            if ($page['placement'] !== 'menu') {
                // 'footer' → pied de page (getFooter), 'none' → lien direct.
                continue;
            }
            if (!$this->pageVisible($page)) {
                continue;
            }
            $page_items[] = new Menu(
                $page['menu'],
                $this->pageUrl($tree, $page),
                '',
                ['rel' => 'nofollow']
            );
        }

        // Outils réservés aux membres connectés.
        $member_items = [];
        if (Auth::check()) {
            $member_items[] = new Menu(
                I18N::translate('Renseignements manquants'),
                route('module', ['tree' => $tree->name(), 'module' => $this->name(), 'action' => self::ACTION]),
                '',
                ['rel' => 'nofollow']
            );

            $member_items[] = new Menu(
                I18N::translate('Annuaire'),
                route('module', ['tree' => $tree->name(), 'module' => $this->name(), 'action' => self::ACTION_ANNUAIRE]),
                '',
                ['rel' => 'nofollow']
            );
        }

        $items = array_merge($member_items, $page_items);

        if ($items === []) {
            return null;
        }

        // Sous-menus passés en TABLEAU au constructeur (signature webtrees
        // 2.2 : __construct($label, $link, $class, $attributes, array $submenus)).
        return new Menu(
            'PPDS',
            '#',
            'menu-icone-' . $this->name(),
            ['rel' => 'nofollow'],
            $items
        );
    }

    /* ---------------------------------------------------------------------
     * PAGES GUIDÉES
     * Chaque page = 5 préférences : ppds_page_{i}_menu/_title/_body/
     * _placement/_visibility. Nombre illimité de pages.
     * ------------------------------------------------------------------ */

    /**
     * Cache par requête de pagesList() : la liste est demandée plusieurs
     * fois par page (getMenu, getFooter, bodyContent, pageShow) ; chaque
     * appel refaisait une requête module_setting + 4 getPreference par
     * page. Invalidé à chaque enregistrement administrateur.
     */
    private static ?array $pages_cache = null;

    /** Invalide le cache de pagesList() (après écriture des préférences). */
    private function resetPagesListCache(): void
    {
        self::$pages_cache = null;
    }

    /**
     * Liste des pages guidées définies, triées par index.
     * Une page dont le titre de menu est vide est ignorée.
     *
     * @return array<int,array{index:int,menu:string,title:string,body:string,placement:string,visibility:string}>
     */
    private function pagesList(): array
    {
        if (self::$pages_cache !== null) {
            return self::$pages_cache;
        }

        $rows = DB::table('module_setting')
            ->where('module_name', '=', $this->name())
            ->where('setting_name', 'LIKE', self::PREF_PAGE . '%_menu')
            ->get();

        $pages = [];
        foreach ($rows as $row) {
            $name = (string) $row->setting_name;

            if (!str_starts_with($name, self::PREF_PAGE) || !str_ends_with($name, '_menu')) {
                continue;
            }

            $i = (int) substr($name, strlen(self::PREF_PAGE), -strlen('_menu'));

            if ($i < 1) {
                continue;
            }

            $menu = trim((string) $this->getPreference(self::PREF_PAGE . $i . '_menu', ''));

            if ($menu === '') {
                continue;
            }

            $placement  = (string) $this->getPreference(self::PREF_PAGE . $i . '_placement', 'menu');
            $visibility = (string) $this->getPreference(self::PREF_PAGE . $i . '_visibility', 'all');

            $pages[$i] = [
                'index'      => $i,
                'menu'       => $menu,
                'title'      => trim((string) $this->getPreference(self::PREF_PAGE . $i . '_title', '')) ?: $menu,
                'body'       => (string) $this->getPreference(self::PREF_PAGE . $i . '_body', ''),
                'placement'  => in_array($placement, ['menu', 'top', 'footer', 'none'], true) ? $placement : 'menu',
                'visibility' => in_array($visibility, ['all', 'visitors', 'members', 'admin'], true) ? $visibility : 'all',
            ];
        }

        ksort($pages);

        return self::$pages_cache = $pages;
    }

    /** URL d'une page guidée. */
    private function pageUrl(Tree $tree, array $page): string
    {
        return $this->ppdsUrl(self::ROUTE_PAGE_URL, [
            'tree' => $tree->name(),
            'p'    => $page['index'],
        ]);
    }

    /**
     * Réglages du site (préférences du module, éditables dans l'admin des
     * pages guidées) : mail de contact, page guidée « Fiche de
     * renseignement », lien « Statistiques » du pied de page.
     */

    private const string PREF_CONTACT_EMAIL = 'ppds_contact_email';

    /** Bandeau téléversé : extension enregistrée (vide = aucun bandeau). */
    private const string PREF_BANNER_EXT    = 'ppds_banner_ext';

    /** Favicon téléversé : extension enregistrée (vide = aucun favicon). */
    private const string PREF_FAVICON_EXT   = 'ppds_favicon_ext';

    /** MP3 téléversé : extension enregistrée (vide = aucune musique). */
    private const string PREF_MP3_EXT       = 'ppds_mp3_ext';

    /** Bandeau téléversé : extensions acceptées. */
    private const array BANNER_EXTENSIONS = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
    ];

    /** Favicon téléversé : extensions acceptées. */
    private const array FAVICON_EXTENSIONS = [
        'ico'  => 'image/x-icon',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
    ];

    private const int MAX_IMAGE_UPLOAD_BYTES = 5242880;
    private const int MAX_AUDIO_UPLOAD_BYTES = 10485760;
    private const string PREF_FICHE_PAGE    = 'ppds_fiche_page';
    private const string PREF_STATS_URL     = 'ppds_footer_stats_url';
    private const string PREF_STATS_LABEL   = 'ppds_footer_stats_label';

    /** Adresse mail de contact (vide = aucun lien mail généré). */
    private function contactEmail(): string
    {
        return trim((string) $this->getPreference(self::PREF_CONTACT_EMAIL, ''));
    }

    private function isSafeHttpUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    private function uploadedFileMime(UploadedFileInterface $file): string
    {
        $path = $file->getStream()->getMetadata('uri');

        if (!is_string($path) || $path === '' || !is_file($path) || !function_exists('mime_content_type')) {
            return '';
        }

        $mime = mime_content_type($path);

        return is_string($mime) ? $mime : '';
    }

    /** mailto: complet (vide si aucun mail configuré). */
    private function contactMailto(string $subject = '', string $body = ''): string
    {
        $email = $this->contactEmail();

        if ($email === '') {
            return '';
        }

        $url = 'mailto:' . $email;

        if ($subject !== '') {
            $url .= '?subject=' . rawurlencode($subject);
        }

        if ($body !== '') {
            $url .= ($subject !== '' ? '&' : '?') . 'body=' . rawurlencode($body);
        }

        return $url;
    }

    /** URL de la page guidée « Fiche de renseignement » (vide si non configurée). */
    private function ficheUrl(Tree $tree): string
    {
        $index = (int) $this->getPreference(self::PREF_FICHE_PAGE, '0');

        if ($index < 1) {
            return '';
        }

        return $this->ppdsUrl(self::ROUTE_PAGE_URL, ['tree' => $tree->name(), 'p' => $index]);
    }

    /** Remplace les jetons de réglages dans le HTML de l'accueil. */
    private function applySettingsTokens(string $html, Tree $tree): string
    {
        $mailto = $this->contactMailto();

        $html = str_replace('[[mail-contact]]', $mailto !== '' ? $mailto : '#', $html);

        // Jeton [[contact-lien]] : « contacter » avec, au survol, une popup
        // courte (même mécanique ppds-merci/ppds-popup que « par courrier »
        // et « par téléphone »). Le libellé reste un VRAI lien : l'adresse
        // est stockée ENCODÉE (base64) et le mailto n'est assemblé qu'AU
        // CLIC (script délégué global, voir bodyContent) — l'adresse en
        // clair n'apparaît jamais dans le HTML. Sans mail configuré :
        // élément non cliquable ; la popup rappelle le réglage à
        // l'ADMINISTRATEUR et reste générique pour les visiteurs.
        if (str_contains($html, '[[contact-lien]]')) {
            if ($mailto !== '') {
                $popup = '<span class="ppds-popup">Pour obtenir un compte utilisateur et accéder aux données protégées (Confidentialité)</span>';
                $html  = str_replace('[[contact-lien]]',
                    '<a href="#" data-ppds-mail="' . e(base64_encode($this->contactEmail())) . '" class="ppds-merci" tabindex="0"><strong>contacter</strong>' . $popup . '</a>', $html);
            } else {
                $popup = Auth::isAdmin()
                    ? '<span class="ppds-popup">Administration : renseignez le « Mail de contact » dans les Réglages du site de PPDS (Administrer les pages guidées) pour activer le lien.</span>'
                    : '<span class="ppds-popup">Pour obtenir un compte utilisateur et accéder aux données protégées (Confidentialité)</span>';
                $html = str_replace('[[contact-lien]]',
                    '<span class="ppds-merci" tabindex="0"><strong>contacter</strong>' . $popup . '</span>', $html);
            }
        }
        $html = str_replace('[[lien-fiche]]', $this->ficheUrl($tree) !== '' ? $this->ficheUrl($tree) : '#', $html);
        $html = str_replace('[[banniere]]', $this->bannerUrl(), $html);

// Jetons statistiques PPDS : comptage SANS filtre de confidentialité
        // (mêmes chiffres pour tous, visiteurs inclus), à la différence des
        // jetons natifs webtrees #totalIndividuals# (filtrés).
        if (str_contains($html, '[[individus-arbre]]') || str_contains($html, '[[familles-arbre]]')) {
            $html = str_replace('[[individus-arbre]]', (string) DB::table('individuals')->where('i_file', '=', $tree->id())->count(), $html);
            $html = str_replace('[[familles-arbre]]', (string) DB::table('families')->where('f_file', '=', $tree->id())->count(), $html);
        }

        $generations = 0;

        if (str_contains($html, '[[generations-racine]]')) {
            $root = $this->resolveRoot($tree)['person'];

            if ($root !== null) {
                // 1) Générations d'ancêtres (la racine = génération 1)
                $sosa = $this->sosaAncestors($root, 31)['people'];
                $gen_anc = $sosa !== [] ? strlen(decbin((int) max(array_keys($sosa)))) : 1;

                // 2) Générations de descendants (la racine = génération 1)
                $gen_desc = $this->branchStats($root)['generations'];

                // Total sans compter la génération de la racine en double
                $generations = $gen_anc + $gen_desc - 1;
            }

            $html = str_replace('[[generations-racine]]', (string) $generations, $html);
        }

        // Liens dynamiques vers les listes d'individus et de familles (sans URL en dur)
        if (str_contains($html, '[[url-individus]]')) {
            $url_individus = route(IndividualListModule::class, ['tree' => $tree->name()]);
            $html = str_replace('[[url-individus]]', e($url_individus), $html);
        }

        if (str_contains($html, '[[url-familles]]')) {
            $url_familles = route(FamilyListModule::class, ['tree' => $tree->name()]);
            $html = str_replace('[[url-familles]]', e($url_familles), $html);
        }

        // Lien dynamique vers l'éventail des ancêtres (sans URL en dur)
        if (str_contains($html, '[[url-generations]]')) {
            $root = $this->resolveRoot($tree)['person'];

            $xref_visiteur = $this->visitorXref($tree);
            if ($xref_visiteur !== null) {
                $choisi = Registry::individualFactory()->make($xref_visiteur, $tree);
                if ($choisi instanceof Individual && $choisi->canShow()) {
                    $root = $choisi;
                }
            }

            $url_gen = '#';

            if ($root !== null) {
                try {
                    $module = Registry::container()->get(ModuleService::class)->findByName('_webtrees-fan-chart_');
                    if ($module !== null && method_exists($module, 'chartUrl')) {
                        $url_gen = $module->chartUrl($root);
                        $nb_gen = ($generations > 0) ? $generations : self::GENERATIONS;

                        if (preg_match('/([?&])generations=\d+/', $url_gen)) {
                            $url_gen = preg_replace('/([?&])generations=\d+/', '${1}generations=' . $nb_gen, $url_gen);
                        } else {
                            $url_gen .= (str_contains($url_gen, '?') ? '&' : '?') . 'generations=' . $nb_gen;
                        }
                        $url_gen .= '&ppds_fullscreen=1';
                    }
                } catch (\Throwable) {
                    $url_gen = '#';
                }
            }

            $html = str_replace('[[url-generations]]', e($url_gen), $html);
        }

        return $html;
    }

    /**
     * Dossier public du module : images téléversées par l'administrateur
     * (bandeau…). Directement accessibles par URL (aucune dépendance à la
     * réécriture d'URL de l'hébergeur).
     */
    private function bannerDir(): string
    {
        return __DIR__ . '/public/';
    }

    /**
     * URL publique du bandeau téléversé (chaîne vide si aucun).
     * Le paramètre v= (date de modification) invalide le cache navigateur
     * à chaque nouveau téléversement.
     */
    private function bannerUrl(): string
    {
        $ext = (string) $this->getPreference(self::PREF_BANNER_EXT, '');

        if ($ext === '' || !is_file($this->bannerDir() . 'banner.' . $ext)) {
            return '';
        }

        $mtime = @filemtime($this->bannerDir() . 'banner.' . $ext);

        return $this->webtreesBasePath() . 'modules_v4/ppds/public/banner.' . $ext . '?v=' . ($mtime !== false ? $mtime : self::VERSION);
    }

    /**
     * Favicon téléversé : URL publique directe (comme le bandeau), dans le
     * dossier public/ du module — AUCUNE réécriture d'URL ni .htaccess
     * nécessaire (pages perso Free : les fichiers servis directement sous
     * modules_v4/ fonctionnent ; le paramètre v= (mtime) contourne le
     * cache agressif de l'hébergeur).
     */
    private function faviconUrl(): string
    {
        $ext = (string) $this->getPreference(self::PREF_FAVICON_EXT, '');

        if ($ext === '' || !is_file($this->bannerDir() . 'favicon.' . $ext)) {
            return '';
        }

        $mtime = @filemtime($this->bannerDir() . 'favicon.' . $ext);

        return $this->webtreesBasePath() . 'modules_v4/ppds/public/favicon.' . $ext . '?v=' . ($mtime !== false ? $mtime : self::VERSION);
    }

    /**
     * MP3 téléversé : URL publique directe (dossier public/ du module,
     * servi directement — compatible pages perso Free, sans réécriture).
     */
    private function mp3Url(): string
    {
        $ext = (string) $this->getPreference(self::PREF_MP3_EXT, '');

        if ($ext === '' || !is_file($this->bannerDir() . 'musique.' . $ext)) {
            return '';
        }

        $mtime = @filemtime($this->bannerDir() . 'musique.' . $ext);

        return $this->webtreesBasePath() . 'modules_v4/ppds/public/musique.' . $ext . '?v=' . ($mtime !== false ? $mtime : self::VERSION);
    }

    /**
     * Publication du favicon à la RACINE du site (dossier public/ de
     * webtrees) : Firefox et quelques outils vont chercher les fichiers
     * physiques (favicon.ico, favicon-32.png, apple-touch-icon.png…)
     * en court-circuitant les balises <link>. Le module écrit donc des
     * copies à chaque téléversement (redimensionnées si GD est
     * disponible, sinon copies de l'image source) et les supprime à la
     * suppression du favicon — plus aucune manipulation FTP manuelle.
     *
     * @return bool false si le dossier n'est pas inscriptible (le favicon
     *              du module reste fonctionnel via la balise <link>).
     */
    private function publishFavicon(string $ext): bool
    {
        $source = $this->bannerDir() . 'favicon.' . $ext;

        if (!is_file($source)) {
            return false;
        }

        // Racine du site : modules_v4/ppds/module.php → deux niveaux au-dessus.
        $public = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR;

        if (!is_dir($public) || !is_writable($public)) {
            return false;
        }

        // Copie brute pour favicon.ico (les navigateurs lisent le contenu
        // réel, une image png/gif/svg y est acceptée) et pour apple-touch.
        @copy($source, $public . 'favicon.ico');
        @copy($source, $public . 'apple-touch-icon.png');

        // Copies dimensionnées : GD si disponible, sinon copie simple.
        $sizes  = [16, 32, 128, 132, 152, 167, 180, 192];
        $scaled = extension_loaded('gd') && in_array($ext, ['png', 'gif', 'jpg', 'jpeg', 'webp'], true)
            && (bool) (function_exists('imagecreatetruecolor'));

        foreach ($sizes as $size) {
            $target = $public . 'favicon-' . $size . '.png';

            if ($scaled && $this->resizeImage($source, $ext, $target, $size)) {
                continue;
            }

            @copy($source, $target);
        }

        return true;
    }

    /**
     * Retrait des copies racine publiées (suppression du favicon).
     */
    private function unpublishFavicon(): void
    {
        $public = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR;

        if (!is_dir($public)) {
            return;
        }

        @unlink($public . 'favicon.ico');
        @unlink($public . 'apple-touch-icon.png');

        foreach ([16, 32, 128, 132, 152, 167, 180, 192] as $size) {
            @unlink($public . 'favicon-' . $size . '.png');
        }
    }

    /**
     * Redimensionnement d'image avec GD (carré, qualité correcte).
     */
    private function resizeImage(string $source, string $ext, string $target, int $size): bool
    {
        try {
            $image = match ($ext) {
                'png'  => @imagecreatefrompng($source),
                'gif'  => @imagecreatefromgif($source),
                'jpg', 'jpeg' => @imagecreatefromjpeg($source),
                'webp' => @imagecreatefromwebp($source),
                default => false,
            };

            if ($image === false) {
                return false;
            }

            $width  = (int) imagesx($image);
            $height = (int) imagesy($image);
            $side   = min($width, $height);

            // Recadrage carré centré puis mise à l'échelle (fond transparent).
            $square = imagecreatetruecolor($size, $size);

            if ($square === false) {
                imagedestroy($image);
                return false;
            }

            imagealphablending($square, false);
            imagesavealpha($square, true);
            $transparent = imagecolorallocatealpha($square, 0, 0, 0, 127);
            imagefilledrectangle($square, 0, 0, $size, $size, $transparent);
            imagecopyresampled(
                $square, $image,
                0, 0, (int) (($width - $side) / 2), (int) (($height - $side) / 2),
                $size, $size, $side, $side
            );

            $ok = imagepng($square, $target);

            imagedestroy($image);
            imagedestroy($square);

            return (bool) $ok;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * La page est-elle visible pour le visiteur courant ?
     * all = tous ; members = membres connectés ; admin = administrateur.
     */
   private function pageVisible(array $page): bool
{
    $visibility = $page['visibility'] ?? 'all';

    // Visiteurs non connectés uniquement
    if ($visibility === 'visitors') {
        return !Auth::check();
    }

    // Membres connectés uniquement
    if ($visibility === 'members') {
        return Auth::check();
    }

    // Administrateurs uniquement
    if ($visibility === 'admin') {
        return Auth::isAdmin();
    }

    // Tous les utilisateurs
    return true;
}
    /** Supprime (vide) les préférences d'une page. */
    private function deletePagePrefs(int $i): void
    {
        $this->resetPagesListCache();

        foreach (['menu', 'title', 'body', 'placement', 'visibility'] as $suffix) {
            $this->setPreference(self::PREF_PAGE . $i . '_' . $suffix, '');
        }
    }

    /**
     * Affichage d'une page guidée : /ppds-page/{p}.
     */
    private function pageShow(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        $p     = (int) $request->getAttribute('p');
        $pages = $this->pagesList();

        if (!isset($pages[$p])) {
            throw new HttpNotFoundException('Cette page guidée n’existe pas ou a été supprimée.');
        }

        $page = $pages[$p];

        if (!$this->pageVisible($page)) {
            if (!Auth::check()) {
                return redirect(route(LoginPage::class, [
                    'tree' => $tree->name(),
                    'url'  => (string) $request->getUri(),
                ]));
            }

            throw new HttpAccessDeniedException('Cette page n’est pas accessible avec ce compte.');
        }

        $this->layout = 'layouts/default';

        return $this->viewResponse($this->name() . '::guide-page', [
            'tree'       => $tree,
            'title'      => $page['title'],
            'page_title' => $page['title'],
            'page_body'  => $page['body'],
        ]);
    }

    /**
     * Administration des pages guidées (admin seulement) : formulaire.
     */
    private function pagesAdminShow(ServerRequestInterface $request): ResponseInterface
    {
        if (!Auth::isAdmin()) {
            throw new HttpAccessDeniedException();
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        $pages = $this->pagesList();
        $next  = $pages === [] ? 1 : max(array_keys($pages)) + 1;

        // Édition d'UNE page (?edit=N ou ?edit=new) ou vue d'ensemble
        // (?edit absent : liste + Réglages du site).
        $edit      = (string) ($request->getQueryParams()['edit'] ?? '');
        $edit_page = null;

        if ($edit === 'new') {
            $edit_page = ['index' => $next, 'menu' => '', 'title' => '', 'placement' => 'menu', 'visibility' => 'all', 'body' => ''];
        } elseif ($edit !== '' && isset($pages[(int) $edit])) {
            $edit_page = $pages[(int) $edit];
            $edit      = (string) (int) $edit;
        } else {
            $edit = '';
        }

        $list_url = $this->ppdsUrl(self::ROUTE_PAGES_URL, ['tree' => $tree->name()]);
        $post_url = $list_url;

        // Erreur éventuelle capturée au boot du module (routes/vues non
        // enregistrées) : affichée bien visible à l'administrateur.
        $boot_error = DB::table('module_setting')
            ->where('module_name', $this->name())
            ->where('setting_name', self::BOOT_ERROR_SETTING)
            ->value('setting_value');

        if (is_string($boot_error) && $boot_error !== '') {
            FlashMessages::addMessage('PPDS — erreur au démarrage du module (certaines routes ou vues ne sont pas enregistrées) : ' . $boot_error, 'danger');
        }

        $this->layout = 'layouts/administration';

        return $this->viewResponse($this->name() . '::pages', [
            'title'         => I18N::translate('Pages guidées') . ' — PPDS',
            'tree'          => $tree,
            'pages'         => $pages,
            'edit'          => $edit,
            'edit_page'     => $edit_page,
            'list_url'      => $list_url,
            'next'          => $next,
            'post_url'      => $post_url,
            'contact_email' => $this->contactEmail(),
            'stats_url'     => (string) $this->getPreference(self::PREF_STATS_URL, ''),
            'stats_label'   => (string) $this->getPreference(self::PREF_STATS_LABEL, 'Statistiques'),
            'banner_url'    => $this->bannerUrl(),
            'favicon_url'   => $this->faviconUrl(),
            'mp3_url'       => $this->mp3Url(),
        ]);
    }

    /**
     * Enregistrement des pages guidées (admin seulement).
     */
    private function pagesAdminSave(ServerRequestInterface $request): ResponseInterface
    {
        if (!Auth::isAdmin()) {
            throw new HttpAccessDeniedException();
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        $body      = (array) ($request->getParsedBody() ?? []);
        $submitted = (array) ($body['pages'] ?? []);

        // Les préférences vont changer : la liste des pages doit être relue.
        $this->resetPagesListCache();

        // Réglages du site : mis à jour uniquement si la clé est présente
        // dans la requête POST (évite d'effacer les réglages lorsqu'on
        // enregistre uniquement une page guidée).
        if (array_key_exists('contact_email', $body)) {
            $this->setPreference(self::PREF_CONTACT_EMAIL, trim((string) $body['contact_email']));
        }

        // Réglage « Fiche de renseignement : n° de page guidée » RETIRÉ de
        // l'interface (15 déc. 2026). La préférence PREF_FICHE_PAGE reste
        // lue par ficheUrl() (jeton [[lien-fiche]]) si elle existe déjà en
        // base, mais elle n'est plus modifiable ici.
        if (array_key_exists('stats_url', $body)) {
            $stats_url = trim((string) $body['stats_url']);

            if ($stats_url !== '' && !$this->isSafeHttpUrl($stats_url)) {
                FlashMessages::addMessage('Pied de page : l’URL des statistiques doit être une URL HTTP ou HTTPS valide.', 'danger');
            } else {
                $this->setPreference(self::PREF_STATS_URL, $stats_url);
            }
        }

        if (array_key_exists('stats_label', $body)) {
            $this->setPreference(self::PREF_STATS_LABEL, trim((string) $body['stats_label']) ?: 'Statistiques');
        }

        
        // Bandeau téléversé (image depuis l'ordinateur de l'administrateur).
        $banner = $request->getUploadedFiles()['ppds_banner_file'] ?? null;

        if ($banner instanceof UploadedFileInterface
            && $banner->getError() === UPLOAD_ERR_OK
            && (int) $banner->getSize() > 0) {
            $ext  = strtolower(pathinfo((string) $banner->getClientFilename(), PATHINFO_EXTENSION));
            $mime = $this->uploadedFileMime($banner);
            $size = (int) $banner->getSize();

            if ($size > self::MAX_IMAGE_UPLOAD_BYTES || !isset(self::BANNER_EXTENSIONS[$ext]) || self::BANNER_EXTENSIONS[$ext] !== $mime) {
                FlashMessages::addMessage('Bandeau : format non pris en charge ou fichier trop volumineux (jpeg, png, gif ou webp, 5 Mo maximum).', 'danger');
            } else {
                if (!is_dir($this->bannerDir())) {
                    @mkdir($this->bannerDir(), 0755, true);
                }

                // Ancien fichier supprimé si la nouvelle extension diffère.
                foreach (array_keys(self::BANNER_EXTENSIONS) as $old) {
                    if ($old !== $ext && is_file($this->bannerDir() . 'banner.' . $old)) {
                        @unlink($this->bannerDir() . 'banner.' . $old);
                    }
                }

                try {
                    $banner->moveTo($this->bannerDir() . 'banner.' . $ext);
                    $this->setPreference(self::PREF_BANNER_EXT, $ext);
                } catch (\Throwable $e) {
                    FlashMessages::addMessage('Bandeau : échec de l’enregistrement du fichier (' . $e->getMessage() . ').', 'danger');
                }
            }
        }

        // Case « supprimer le bandeau ».
        if ((string) ($body['banner_delete'] ?? '') !== '') {
            $ext = (string) $this->getPreference(self::PREF_BANNER_EXT, '');

            if ($ext !== '' && is_file($this->bannerDir() . 'banner.' . $ext)) {
                @unlink($this->bannerDir() . 'banner.' . $ext);
            }

            $this->setPreference(self::PREF_BANNER_EXT, '');
        }

        // Favicon téléversé (mécanisme identique au bandeau ; dossier
        // public/ du module, servi directement — compatible pages perso
        // Free, sans réécriture d'URL).
        $favicon = $request->getUploadedFiles()['ppds_favicon_file'] ?? null;

        if ($favicon instanceof UploadedFileInterface
            && $favicon->getError() === UPLOAD_ERR_OK
            && (int) $favicon->getSize() > 0) {
            $ext  = strtolower(pathinfo((string) $favicon->getClientFilename(), PATHINFO_EXTENSION));
            $mime = $this->uploadedFileMime($favicon);
            $size = (int) $favicon->getSize();
            $mimes = ($ext === 'ico' && $mime === 'image/vnd.microsoft.icon')
                ? 'image/vnd.microsoft.icon'
                : (self::FAVICON_EXTENSIONS[$ext] ?? '');

            if ($size > self::MAX_IMAGE_UPLOAD_BYTES || $mimes === '' || $mimes !== $mime) {
                FlashMessages::addMessage('Favicon : format non pris en charge ou fichier trop volumineux (ico, png, gif ou jpeg, 5 Mo maximum).', 'danger');
            } else {
                if (!is_dir($this->bannerDir())) {
                    @mkdir($this->bannerDir(), 0755, true);
                }

                foreach (array_keys(self::FAVICON_EXTENSIONS) as $old) {
                    if ($old !== $ext && is_file($this->bannerDir() . 'favicon.' . $old)) {
                        @unlink($this->bannerDir() . 'favicon.' . $old);
                    }
                }

                try {
                    $favicon->moveTo($this->bannerDir() . 'favicon.' . $ext);
                    $this->setPreference(self::PREF_FAVICON_EXT, $ext);

                    // Publication à la racine du site (Firefox, outils
                    // externes) : copies favicon.ico, favicon-N.png, etc.
                    if (!$this->publishFavicon($ext)) {
                        FlashMessages::addMessage('Favicon : le dossier « public » du site n\'est pas inscriptible — le favicon reste actif via les pages du site, mais déposez une copie manuelle à la racine si besoin.', 'danger');
                    }
                } catch (\Throwable $e) {
                    FlashMessages::addMessage('Favicon : échec de l’enregistrement du fichier (' . $e->getMessage() . ').', 'danger');
                }
            }
        }

        // Case « supprimer le favicon ».
        if ((string) ($body['favicon_delete'] ?? '') !== '') {
            $ext = (string) $this->getPreference(self::PREF_FAVICON_EXT, '');

            if ($ext !== '' && is_file($this->bannerDir() . 'favicon.' . $ext)) {
                @unlink($this->bannerDir() . 'favicon.' . $ext);
            }

            // Retrait des copies racine publiées.
            $this->unpublishFavicon();

            $this->setPreference(self::PREF_FAVICON_EXT, '');
        }

        // MP3 téléversé (joué une fois, au premier clic du visiteur).
        $mp3 = $request->getUploadedFiles()['ppds_mp3_file'] ?? null;

        if ($mp3 instanceof UploadedFileInterface
            && $mp3->getError() === UPLOAD_ERR_OK
            && (int) $mp3->getSize() > 0) {
            $ext  = strtolower(pathinfo((string) $mp3->getClientFilename(), PATHINFO_EXTENSION));
            $mime = $this->uploadedFileMime($mp3);
            $size = (int) $mp3->getSize();

            if ($size > self::MAX_AUDIO_UPLOAD_BYTES || $ext !== 'mp3' || !in_array($mime, ['audio/mpeg', 'audio/mp3'], true)) {
                FlashMessages::addMessage('Musique : format non pris en charge ou fichier trop volumineux (mp3, 10 Mo maximum).', 'danger');
            } else {
                try {
                    if (!is_dir($this->bannerDir())) {
                        @mkdir($this->bannerDir(), 0755, true);
                    }

                    $mp3->moveTo($this->bannerDir() . 'musique.mp3');
                    $this->setPreference(self::PREF_MP3_EXT, 'mp3');
                } catch (\Throwable $e) {
                    FlashMessages::addMessage('Musique : échec de l’enregistrement du fichier (' . $e->getMessage() . ').', 'danger');
                }
            }
        }

        // Case « supprimer la musique ».
        if ((string) ($body['mp3_delete'] ?? '') !== '') {
            if (is_file($this->bannerDir() . 'musique.mp3')) {
                @unlink($this->bannerDir() . 'musique.mp3');
            }

            $this->setPreference(self::PREF_MP3_EXT, '');
        }

        foreach ($submitted as $i => $data) {
            $i    = (int) $i;
            $data = (array) $data;

            if ($i < 1) {
                continue;
            }

            $menu = trim((string) ($data['menu'] ?? ''));

            if ($menu === '') {
                // Champ « titre de menu » vidé : la page est supprimée.
                $this->deletePagePrefs($i);
                continue;
            }

            $this->setPreference(self::PREF_PAGE . $i . '_menu', $menu);
            $this->setPreference(self::PREF_PAGE . $i . '_title', trim((string) ($data['title'] ?? '')) ?: $menu);
            $this->setPreference(self::PREF_PAGE . $i . '_body', (string) ($data['body'] ?? ''));
            $this->setPreference(self::PREF_PAGE . $i . '_placement', in_array($data['placement'] ?? '', ['menu', 'top', 'footer', 'none'], true) ? $data['placement'] : 'menu');
          $this->setPreference(self::PREF_PAGE . $i . '_visibility', in_array($data['visibility'] ?? '', ['all', 'visitors', 'members', 'admin'], true) ? $data['visibility'] : 'all');
		  }

        // Retour : vers la page qui vient d'être éditée (?edit=N), ou vers
        // la vue d'ensemble si l'enregistrement venait des réglages.
        $edited = trim((string) ($body['edit'] ?? ''));

        return redirect($this->ppdsUrl(self::ROUTE_PAGES_URL, [
            'tree' => $tree->name(),
            'edit' => $edited !== '' ? $edited : null,
        ]));
    }
	
    /**
     * Page « Renseignements manquants » (accès direct, menu).
     */
    public function getMissingAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->missingPage($request, (array) $request->getQueryParams());
    }

    /**
     * Page « Renseignements manquants » (soumission du formulaire de filtres).
     * Le formulaire est en POST : la query de l'action (route=...) est conservée,
     * et le jeton CSRF de webtrees est requis.
     */
    public function postMissingAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->missingPage($request, (array) $request->getParsedBody());
    }

    /**
     * Construction de la page (commune GET/POST).
     *
     * @param array<string,mixed> $params
     */
    private function missingPage(ServerRequestInterface $request, array $params): ResponseInterface
    {
        if (!Auth::check()) {
            $tree = $request->getAttribute('tree');

            return redirect($this->ppdsUrl($tree instanceof Tree ? '/login/' . $tree->name() : '/login'));
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        // NB : ne pas écraser $params par getQueryParams() — c'est lui qui
        // contient les critères (GET : query ; POST : corps du formulaire).

        $criteria = $this->requestedCriteria($params);

        // Portée : tous les individus, ancêtres Sosa de la racine, ou les autres.
        $requested_scope = (string) ($params['scope'] ?? 'all');
        $scope           = in_array($requested_scope, ['all', 'sosa', 'other'], true) ? $requested_scope : 'all';

        // Option : afficher aussi les individus sans aucun manque.
        $show_all = ($params['show_all'] ?? '') === '1';

        $sosa_xrefs = null;

        if ($scope === 'sosa' || $scope === 'other') {
            $sosa_xrefs = $this->sosaXrefs($tree);
        }

        [$rows, $counts, $total_individuals] = $this->scanTree($tree, $criteria, $sosa_xrefs, $scope, $show_all);

        $this->layout = 'layouts/default';

        return $this->viewResponse($this->name() . '::missing', [
            'title'             => I18N::translate('Renseignements manquants'),
            'tree'              => $tree,
            'module'            => $this->name(),
            'action'            => self::ACTION,
            // Le formulaire est en POST : l'URL courante (avec route=...) est
            // conservée telle quelle, la query n'est pas remplacée.
            'form_action'       => (string) $request->getUri(),
            'criteria'          => $criteria,
            'criteria_labels'   => $this->criteriaLabels(),
            'media_labels'      => $this->factMediaLabels(),
            'scope'             => $scope,
            'show_all'          => $show_all,
            'rows'              => $rows,
            'counts'            => $counts,
            'total_individuals' => $total_individuals,
        ]);
    }

    /**
     * XREF de tous les ancêtres Sosa de la racine de l'arbre, y compris la racine.
     *
     * @return array<string,bool>
     */
    private function sosaXrefs(Tree $tree): array
    {
        // Racine : l'individu par défaut de l'arbre (PEDIGREE_ROOT_ID, même
        // convention que la carte, les lignées et l'éventail). Plus AUCUN
        // XREF codé en dur : si la préférence est vide ou invalide,
        // la liste est vide et le message d'erreur renvoie vers les
        // préférences de l'arbre.
        $root = $this->resolveRoot($tree)['person'];

        if ($root === null || !$root->canShow()) {
            return [];
        }

        $seen  = [];
        $queue = [$root];

        while ($queue !== []) {
            $individual = array_pop($queue);

            if (isset($seen[$individual->xref()])) {
                continue;
            }

            $seen[$individual->xref()] = true;

            foreach ($individual->childFamilies() as $family) {
                foreach ([$family->husband(), $family->wife()] as $parent) {
                    if ($parent !== null && $parent->canShow() && !isset($seen[$parent->xref()])) {
                        $queue[] = $parent;
                    }
                }
            }
        }

        return $seen;
    }

    /**
     * Critères demandés (cases à cocher du formulaire).
     * Par défaut (premier affichage) : tous les contrôles actifs.
     *
     * @param array<string,mixed> $params
     *
     * @return array<string,bool>
     */
    private function requestedCriteria(array $params): array
    {
        $defaults = [
            'birt_date'  => true,
            'birt_place' => true,
            'deat_date'  => true,
            'deat_place' => true,
            'marr'       => true,
            'buri'       => true,
            'fact_media' => true,
        ];

        // Premier affichage (formulaire non encore soumis) : tous les contrôles actifs.
        if (!array_key_exists('go', $params)) {
            return $defaults;
        }

        $requested = (array) ($params['criteria'] ?? []);
        $criteria  = [];

        foreach (array_keys($defaults) as $key) {
            $criteria[$key] = in_array($key, $requested, true);
        }

        return $criteria;
    }

    /**
     * Libellés des critères.
     *
     * @return array<string,string>
     */
    private function criteriaLabels(): array
    {
        return [
            'birt_date'  => I18N::translate('Date de naissance'),
            'birt_place' => I18N::translate('Lieu de naissance'),
            'deat_date'  => I18N::translate('Date de décès'),
            'deat_place' => I18N::translate('Lieu de décès'),
            'marr'       => I18N::translate('Mariage (époux avec famille)'),
            'buri'       => I18N::translate('Sépulture'),
            'fact_media' => I18N::translate('Média lié aux événements (actes)'),
        ];
    }

    /**
     * Libellés des sous-manques « média d'acte ».
     *
     * @return array<string,string>
     */
    private function factMediaLabels(): array
    {
        return [
            'birt_media' => I18N::translate('Média de l’acte : naissance'),
            'deat_media' => I18N::translate('Média de l’acte : décès'),
            'marr_media' => I18N::translate('Média de l’acte : mariage'),
            'buri_media' => I18N::translate('Média de l’acte : sépulture'),
        ];
    }

    /**
     * Parcourir l'arbre et construire les lignes du tableau.
     *
     * v0.8.2 : SANS AUCUN OBJET WEBTREES. Même la phase 2 lit uniquement la
     * base (individuals.i_gedcom, families.f_gedcom, link, name) : plus
     * d'instanciation d'Individual, plus de dates Carbon (le point le plus
     * lent), plus de displayImage (recherche de médias). Les dates sont
     * traduites du GEDCOM vers un texte français léger, les lieux sont la
     * valeur PLAC, les photos sont remplacées par une icône. Corrige
     * définitivement « Maximum execution time of 30 seconds exceeded »
     * (Free, PHP 30 s).
     *
     * Confidentialité : la page n'est accessible qu'aux visiteurs connectés,
     * qui sur cet arbre voient toutes les fiches (convention du site) ;
     * aucun contrôle canShow individuel n'est donc nécessaire ici.
     *
     * @param Tree                    $tree
     * @param array<string,bool>      $criteria
     * @param array<string,bool>|null $sosa_xrefs
     *
     * @return array{0: array<int,array<string,mixed>>, 1: array<string,int>, 2: int}
     */
    /* ---------------------------------------------------------------------
     * LECTURES SQL COMMUNES (scanTree + buildAnnuaire) — dédoublonnées v1.1.13
     * ------------------------------------------------------------------ */

    private function scanTree(Tree $tree, array $criteria, ?array $sosa_xrefs, string $scope, bool $show_all): array
    {
        $rows              = [];
        $counts            = array_fill_keys(array_keys($criteria), 0);
        $total_individuals = 0;

        $current_year = (int) date('Y');

        /* ---------------- Lectures SQL (tout en une passe) ---------------- */

        $xrefs_of = DB::table('individuals')->where('i_file', '=', $tree->id())->pluck('i_id');

        $families_of = [];
        foreach (DB::table('link')->where('l_file', '=', $tree->id())->where('l_type', '=', 'FAMS')->get(['l_from', 'l_to']) as $r) {
            $families_of[(string) $r->l_from][] = (string) $r->l_to;
        }

        /* ---------------- Petits utilitaires (chaînes pures) ---------------- */

        // Découpe un GEDCOM en blocs de niveau 1 : la méthode commune
        // level1Blocks() (dédoublonnée v1.1.13, elle existait aussi en closure ici).

        $months = [
            'JAN' => 'janv.', 'FEB' => 'févr.', 'MAR' => 'mars', 'APR' => 'avr.',
            'MAY' => 'mai', 'JUN' => 'juin', 'JUL' => 'juil.', 'AUG' => 'août',
            'SEP' => 'sept.', 'OCT' => 'oct.', 'NOV' => 'nov.', 'DEC' => 'déc.',
        ];

        // « 2 DATE BET 1840 AND 1850 » → « entre 1840 et 1850 » (texte léger,
        // équivalent raisonnable de Date::display() sans passer par Carbon).
        $date_text = static function (string $block) use ($months): string {
            if (preg_match('/^2 DATE (.+)$/m', $block, $m) !== 1) {
                return '';
            }

            $text = trim($m[1]);

            $text = preg_replace_callback('/\b(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)\b/', static fn (array $x): string => $months[$x[1]], $text);
            $text = str_replace(
                ['ABT', 'EST', 'CAL', 'AFT', 'BEF', 'BET', 'AND', 'FROM', 'TO'],
                ['vers', 'vers', 'vers', 'après', 'avant', 'entre', 'et', 'de', 'à'],
                $text
            );

            return $text;
        };

        // Valeur du premier « 2 PLAC » du bloc (hiérarchie complète du lieu).
        $place_text = static function (string $block): string {
            return preg_match('/^2 PLAC (.+)$/m', $block, $m) === 1 ? trim($m[1]) : '';
        };

        /* ---------------- Parcours (chaînes pures, très rapide) ---------------- */

        $candidates = [];

        foreach ($xrefs_of as $xref) {
            $xref = (string) $xref;
            // Portée Sosa : ne garder que les ancêtres Sosa, ou au contraire les exclure.
            if ($sosa_xrefs !== null) {
                $is_sosa = isset($sosa_xrefs[$xref]);

                if ($scope === 'sosa' && !$is_sosa) {
                    continue;
                }

                if ($scope === 'other' && $is_sosa) {
                    continue;
                }
            }

            $person = Registry::individualFactory()->make($xref, $tree);

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                continue;
            }

            $total_individuals++;

            $blocks = $this->level1Blocks($this->visibleFactsGedcom($person, ['BIRT', 'DEAT', 'BURI']));

            $birt_block = $blocks['BIRT'][0] ?? '';
            $deat_block = $blocks['DEAT'][0] ?? '';
            $buri_block = $blocks['BURI'][0] ?? '';

            $birt_date  = $birt_block !== '' && str_contains($birt_block, '2 DATE');
            $birt_place = str_contains($birt_block, '2 PLAC');
            $birt_media = str_contains($birt_block, '2 OBJE');

            $dead       = preg_match('/^1 DEAT Y\b/m', $deat_block) === 1 || str_contains($deat_block, '2 DATE');
            $deat_date  = str_contains($deat_block, '2 DATE');
            $deat_place = str_contains($deat_block, '2 PLAC');
            $deat_media = str_contains($deat_block, '2 OBJE');

            $buri_date  = str_contains($buri_block, '2 DATE');
            $buri_media = str_contains($buri_block, '2 OBJE');

            $birth_year = 0;
            if ($birt_date && preg_match('/(\d{4})/', $birt_block, $m) === 1) {
                $birth_year = (int) $m[1];
            }

            $presumed_dead = $dead || ($birth_year > 0 && $current_year - $birth_year > self::PRESUMED_DEAD_AGE);

            // Mariage : première famille ; date valide = bloc MARR avec 2 DATE.
            // Le média de mariage est celui du PREMIER bloc MARR trouvé
            // (même convention que les versions précédentes).
            $has_family   = false;
            $marr_date_ok = false;
            $marr_media   = false;
            $marriage_txt = '';

            foreach ($families_of[$xref] ?? [] as $f_xref) {
                $family = Registry::familyFactory()->make($f_xref, $tree);

                if (!$family instanceof Family || !$family->canShow()) {
                    continue;
                }

                $has_family = true;
                $mblock = $this->level1Blocks($this->visibleFactsGedcom($family, ['MARR']))['MARR'][0] ?? '';

                if ($mblock === '') {
                    continue;
                }

                if (!$marr_date_ok && !$marr_media) {
                    $marr_media = str_contains($mblock, '2 OBJE');
                }

                if (!$marr_date_ok && str_contains($mblock, '2 DATE')) {
                    $marr_date_ok = true;
                    $marriage_txt = $date_text($mblock);
                }
            }

            $missing = [];

            if ($criteria['birt_date'] && !$birt_date) {
                $missing[] = 'birt_date';
                $counts['birt_date']++;
            }

            if ($criteria['birt_place'] && !$birt_place) {
                $missing[] = 'birt_place';
                $counts['birt_place']++;
            }

            if ($criteria['deat_date'] && $presumed_dead && !$deat_date) {
                $missing[] = 'deat_date';
                $counts['deat_date']++;
            }

            if ($criteria['deat_place'] && $presumed_dead && !$deat_place) {
                $missing[] = 'deat_place';
                $counts['deat_place']++;
            }

            if ($criteria['marr'] && $has_family && !$marr_date_ok) {
                $missing[] = 'marr';
                $counts['marr']++;
            }

            if ($criteria['buri'] && $presumed_dead && !$buri_date) {
                $missing[] = 'buri';
                $counts['buri']++;
            }

            // Média d'acte : l'événement existe mais n'est pas documenté par un média.
            if ($criteria['fact_media']) {
                if ($birt_date && !$birt_media) {
                    $missing[] = 'birt_media';
                    $counts['fact_media']++;
                }

                if ($deat_date && !$deat_media) {
                    $missing[] = 'deat_media';
                    $counts['fact_media']++;
                }

                if ($marr_date_ok && !$marr_media) {
                    $missing[] = 'marr_media';
                    $counts['fact_media']++;
                }

                if ($buri_date && !$buri_media) {
                    $missing[] = 'buri_media';
                    $counts['fact_media']++;
                }
            }

            if ($missing === [] && !$show_all) {
                continue;
            }

            $nm = $this->nameData($person);

            $candidates[$xref] = [
                'full'    => $nm['full'] !== '' ? $nm['full'] : e($xref),
                'surn'    => $nm['surn'],
                'givn'    => $nm['givn'],
                'missing' => $missing,
                'fm'      => ['birt' => $birt_media, 'deat' => $deat_media, 'marr' => $marr_media, 'buri' => $buri_media],
                'bd'      => $date_text($birt_block),
                'bp'      => $place_text($birt_block),
                'dd'      => $date_text($deat_block),
                'dp'      => $place_text($deat_block),
                'bu'      => $date_text($buri_block),
                'mg'      => $marriage_txt,
            ];
        }

        // Tri par nom (surn puis givn), comme l'affichage.
        uasort($candidates, static function (array $a, array $b): int {
            $cmp = strcasecmp($a['surn'], $b['surn']);

            return $cmp !== 0 ? $cmp : strcasecmp($a['givn'], $b['givn']);
        });

        /* ---------------- Construction des lignes affichées ---------------- */

        $individual_url = $this->frontControllerPrefix() . '%2Ftree%2F' . rawurlencode($tree->name()) . '%2Findividual%2F';

        foreach ($candidates as $xref => $c) {
            $rows[] = [
                'xref'        => $xref,
                'url'         => $individual_url . rawurlencode($xref),
                'givn'        => $c['givn'],
                'surn'        => $c['surn'],
                // n_full contient déjà le HTML webtrees (spans NAME/SURN) :
                // sortie brute, comme getAllNames()['full'] auparavant.
                'full_name'   => $c['full'],
                // Colonne photo supprimée (v0.8.3) : la recherche du portrait
                // (displayImage + médias) était trop lente sur Free.
                'birth_date'  => $c['bd'],
                'birth_place' => $c['bp'],
                'death_date'  => $c['dd'],
                'death_place' => $c['dp'],
                'marriage'    => $c['mg'],
                'burial'      => $c['bu'],
                'fact_media'  => $c['fm'],
                'missing'     => $c['missing'],
            ];
        }

        return [$rows, $counts, $total_individuals];
    }

    /* ---------------------------------------------------------------------
     * ANNUAIRE (v0.9.0) — coordonnées des personnes vivantes
     * ------------------------------------------------------------------ */

    /**
     * Page « Annuaire » (accès direct, menu).
     */
    public function getAnnuaireAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->annuairePage($request, (array) $request->getQueryParams());
    }

    /**
     * Page « Annuaire » (soumission du formulaire de mode). POST : la query
     * de l'action (route=...) est conservée, jeton CSRF requis.
     *
     * le POST peut aussi porter l'enregistrement des coordonnées
     * d'une fiche (champ ppds_contact_save) — voir saveContact().
     */
    public function postAnnuaireAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->annuairePage($request, (array) $request->getParsedBody());
    }

    /**
     * Construction de la page (commune GET/POST).
     *
     * Modes :
     *  - 'person'  : annuaire, une ligne par personne vivante avec coordonnées ;
     *  - 'couple'  : une ligne par couple (les deux époux vivants et joints) ;
     *  - 'missing' : personnes vivantes SANS coordonnées, à relancer.
     *
     * Les enfants de moins de ANNUAIRE_MIN_AGE ans ne sont jamais listés.
     *
     * @param array<string,mixed> $params
     */
    private function annuairePage(ServerRequestInterface $request, array $params): ResponseInterface
    {
        if (!Auth::check()) {
            $tree = $request->getAttribute('tree');

            return redirect($this->ppdsUrl($tree instanceof Tree ? '/login/' . $tree->name() : '/login'));
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        if (!$tree instanceof Tree) {
            throw new HttpNotFoundException('Arbre introuvable');
        }

        // enregistrement des coordonnées d'une fiche (formulaire
        // d'édition de l'annuaire) — puis retour à la page d'annuaire.
        if (isset($params['ppds_contact_save'])) {
            return $this->saveContact($request, $tree, $params);
        }

        $mode = (string) ($params['mode'] ?? 'person');

        if (!in_array($mode, ['person', 'couple', 'missing'], true)) {
            $mode = 'person';
        }

        [$rows, $total] = $this->buildAnnuaire($tree, $mode);

        $this->layout = 'layouts/default';

        return $this->viewResponse($this->name() . '::annuaire', [
            'title'       => I18N::translate('Annuaire'),
            'tree'        => $tree,
            'module'      => $this->name(),
            'action'      => self::ACTION_ANNUAIRE,
            'form_action' => (string) $request->getUri(),
            'mode'        => $mode,
            'rows'        => $rows,
            'total'       => $total,
            'min_age'     => self::ANNUAIRE_MIN_AGE,
        ]);
    }

    /**
     * Découpe un GEDCOM en blocs de niveau 1 : balise => liste des blocs.
     *
     * @return array<string,list<string>>
     */
    private function level1Blocks(string $gedcom): array
    {
        $out = [];
        $tag = null;
        $buf = [];

        foreach (explode("\n", str_replace("\r", '', $gedcom)) as $line) {
            if (preg_match('/^1 (\w+)/', $line, $m) === 1) {
                if ($tag !== null) {
                    $out[$tag][] = implode("\n", $buf);
                }
                $tag = $m[1];
                $buf = [$line];
            } elseif ($tag !== null) {
                $buf[] = $line;
            }
        }

        if ($tag !== null) {
            $out[$tag][] = implode("\n", $buf);
        }

        return $out;
    }

    private function nameData(Individual $person): array
    {
        $names = $person->getAllNames();
        $primary = $person->getPrimaryName();

        return [
            'full' => $person->fullName(),
            'surn' => (string) ($names[$primary]['surn'] ?? ''),
            'givn' => (string) ($names[$primary]['givn'] ?? ''),
        ];
    }

    private function visibleFactsGedcom(GedcomRecord $record, array $tags): string
    {
        $gedcom = '';

        foreach ($record->facts($tags) as $fact) {
            if ($fact->canShow()) {
                $gedcom .= "\n" . $fact->gedcom();
            }
        }

        return $gedcom;
    }

    /**
     * Une personne est-elle vivante ? (pas de décès, ni naissance de plus de
     * MAX_LIVING_AGE ans — même convention que le reste du site.)
     * Retourne aussi son âge approché (-1 si inconnu).
     *
     * @return array{living:bool, age:int}
     */
    private function livingStatus(string $gedcom, int $current_year): array
    {
        $blocks = $this->level1Blocks($gedcom);

        $deat_block = $blocks['DEAT'][0] ?? '';

        if (preg_match('/^1 DEAT Y\b/m', $deat_block) === 1 || str_contains($deat_block, '2 DATE')) {
            return ['living' => false, 'age' => -1];
        }

        $birt_block = $blocks['BIRT'][0] ?? '';
        $age        = -1;

        if ($birt_block !== '' && preg_match('/(\d{4})/', $birt_block, $m) === 1) {
            $age = $current_year - (int) $m[1];

            if ($age > self::MAX_LIVING_AGE) {
                return ['living' => false, 'age' => $age];
            }
        }

        return ['living' => true, 'age' => $age];
    }

    /**
     * Adresse postale d'une fiche (bloc 1 ADDR + sous-lignes).
     */
    private function annuaireAddressText(string $addr_block): string
    {
        $parts = [];

        foreach (explode("\n", $addr_block) as $line) {
            if (preg_match('/^1 ADDR ?(.*)$/', $line, $m) === 1) {
                $parts[] = trim($m[1]);
            } elseif (preg_match('/^2 (ADR1|ADR2|CITY|STAE|STAL|POST|CTRY|CONT) ?(.*)$/', $line, $m) === 1) {
                $parts[] = trim($m[2]);
            }
        }

        return implode('<br>', array_map(
            static fn (string $p): string => e($p),
            array_filter($parts, static fn (string $p): bool => $p !== '')
        ));
    }

    /**
     * découpe un bloc 1 ADDR en valeurs de formulaire
     * (lignes d'adresse, code postal, ville, pays).
     *
     * @return array{lines:list<string>, postal:string, ville:string, pays:string}
     */
    private function annuaireAddressParts(string $addr_block): array
    {
        $lines  = [];
        $postal = '';
        $ville  = '';
        $pays   = '';

        foreach (explode("\n", $addr_block) as $line) {
            if (preg_match('/^1 ADDR ?(.*)$/', $line, $m) === 1) {
                $lines[] = trim($m[1]);
            } elseif (preg_match('/^2 CONT ?(.*)$/', $line, $m) === 1) {
                $lines[] = trim($m[1]);
            } elseif (preg_match('/^2 CONC ?(.*)$/', $line, $m) === 1) {
                $lines[] = (array_pop($lines) ?? '') . trim($m[1]);
            } elseif (preg_match('/^2 POST ?(.*)$/', $line, $m) === 1) {
                $postal = trim($m[1]);
            } elseif (preg_match('/^2 CITY ?(.*)$/', $line, $m) === 1) {
                $ville = trim($m[1]);
            } elseif (preg_match('/^2 CTRY ?(.*)$/', $line, $m) === 1) {
                $pays = trim($m[1]);
            }
        }

        return [
            'lines'  => array_values(array_filter($lines, static fn (string $l): bool => $l !== '')),
            'postal' => $postal,
            'ville'  => $ville,
            'pays'   => $pays,
        ];
    }

    /**
     * lit les coordonnées d'une fiche : d'abord les sous-étiquettes de
     * niveau 2 des résidences « 1 RESI » (GEDCOM 5.5), puis les anciens
     * faits de niveau 1 (ADDR, PHON, EMAIL). Le bloc ADDR est renvoyé
     * renivellé (« 1 ADDR », « 2 CONT »…) pour les helpers d'affichage.
     *
     * @return array{addr_block:string, phone:string, email:string}
     */
    private function annuaireContactFromGedcom(string $gedcom): array
    {
        $blocks = $this->level1Blocks($gedcom);

        $addr_block = '';
        $phone      = '';
        $email      = '';

        foreach ($blocks['RESI'] ?? [] as $resi) {
            $addr_lines = [];
            $capture    = false;

            foreach (explode("\n", str_replace("\r", '', $resi)) as $line) {
                if (preg_match('/^2 ADDR(?: (.*))?$/', $line, $m) === 1) {
                    $capture      = true;
                    $addr_lines[] = '1 ADDR' . (($m[1] ?? '') !== '' ? ' ' . $m[1] : '');
                    continue;
                }

                if ($capture && preg_match('/^3 (.*)$/', $line, $m) === 1) {
                    $addr_lines[] = '2 ' . $m[1];
                    continue;
                }

                $capture = false;

                if ($phone === '' && preg_match('/^2 PHON ?(.+)$/', $line, $m) === 1) {
                    $phone = trim($m[1]);
                }

                if ($email === '' && preg_match('/^2 EMAIL ?(.+)$/', $line, $m) === 1) {
                    $email = trim($m[1]);
                }
            }

            if ($addr_block === '' && $addr_lines !== []) {
                $addr_block = implode("\n", $addr_lines);
            }
        }

        if ($addr_block === '' && ($blocks['ADDR'][0] ?? '') !== '') {
            $addr_block = $blocks['ADDR'][0];
        }

        if ($phone === '' && preg_match('/^1 PHON ?(.+)$/m', $blocks['PHON'][0] ?? '', $m) === 1) {
            $phone = trim($m[1]);
        }

        if ($email === '' && preg_match('/^1 EMAIL ?(.+)$/m', $blocks['EMAIL'][0] ?? '', $m) === 1) {
            $email = trim($m[1]);
        }

        return ['addr_block' => $addr_block, 'phone' => $phone, 'email' => $email];
    }

    private function canEditContact(Tree $tree, string $xref): bool
    {
        if (!Auth::check()) {
            return false;
        }

        $person = Registry::individualFactory()->make($xref, $tree);

        return $person instanceof Individual && $person->canEdit();
    }

    /**
     * enregistre les coordonnées soumises par le formulaire de
     * l'annuaire (mécanisme natif des changements en attente de webtrees),
     * puis retourne à la page d'annuaire (mode conservé).
     *
     * @param array<string,mixed> $params
     */
    private function saveContact(ServerRequestInterface $request, Tree $tree, array $params): ResponseInterface
    {
        $xref = (string) ($params['xref'] ?? '');

        if (!$this->canEditContact($tree, $xref)) {
            throw new HttpAccessDeniedException('Modification des coordonnées non autorisée');
        }

        $individual = Registry::individualFactory()->make($xref, $tree);

        if (!$individual instanceof Individual || !$individual->canEdit()) {
            throw new HttpAccessDeniedException('Modification des coordonnées non autorisée');
        }

        $individual = Auth::checkIndividualAccess($individual, true);

        $contacts = [
            'adresse'   => (string) ($params['adresse'] ?? ''),
            'postal'    => (string) ($params['postal'] ?? ''),
            'ville'     => (string) ($params['ville'] ?? ''),
            'pays'      => (string) ($params['pays'] ?? ''),
            'telephone' => (string) ($params['telephone'] ?? ''),
            'courriel'  => (string) ($params['courriel'] ?? ''),
        ];

        $this->applyContactResi($individual, $contacts);

        FlashMessages::addMessage(I18N::translate('Les coordonnées ont été enregistrées.') . ' '
            . I18N::translate('Elles apparaîtront dans l’annuaire après validation par un administrateur si la modération est en vigueur.'), 'success');

        return redirect((string) $request->getUri());
    }

    /**
     * enregistre les coordonnées dans une RÉSIDENCE (GEDCOM 5.5 :
     * sous-étiquettes de niveau 2 de « 1 RESI ») et supprime les anciens
     * faits de niveau 1 (ADDR, PHON, EMAIL), devenus doublons.
     * Cible : la première résidence portant déjà des coordonnées, sinon
     * la première résidence sans date, sinon création d'une nouvelle
     * résidence. Signatures webtrees 2.2 : le GEDCOM est une CHAÎNE.
     *
     * @param array{adresse:string, postal:string, ville:string, pays:string, telephone:string, courriel:string} $contacts
     */
    private function applyContactResi(Individual $individual, array $contacts): void
    {
        // Migration : suppression des anciens faits de niveau 1.
        foreach (['ADDR', 'PHON', 'EMAIL'] as $tag) {
            foreach ($individual->facts([$tag]) as $fact) {
                $individual->deleteFact($fact->id(), true);
            }
        }

        $nouveau_bloc = $this->contactResiSubGedcom($contacts);

        $facts = $individual->facts(['RESI'])->values();
        $cible = null;

        foreach ($facts as $fact) {
            if (preg_match('/^2 (ADDR|PHON|EMAIL)( |$)/m', $fact->gedcom()) === 1) {
                $cible = $fact;
                break;
            }
        }

        if ($cible === null) {
            foreach ($facts as $fact) {
                if (preg_match('/^2 DATE( |$)/m', $fact->gedcom()) !== 1) {
                    $cible = $fact;
                    break;
                }
            }
        }

        if ($cible === null) {
            if ($nouveau_bloc !== '') {
                $individual->createFact("1 RESI\n" . $nouveau_bloc, true);
            }

            return;
        }

        $epure = $this->resiSansCoordonnees($cible->gedcom());

        if ($nouveau_bloc === '') {
            // Plus de coordonnées : supprimer la résidence si elle ne
            // portait QUE les coordonnées, sinon la conserver épurée.
            if ($epure === '1 RESI') {
                $individual->deleteFact($cible->id(), true);
            } elseif ($epure !== $cible->gedcom()) {
                $individual->updateFact($cible->id(), $epure, true);
            }

            return;
        }

        $gedcom = $epure . "\n" . $nouveau_bloc;

        if ($gedcom !== $cible->gedcom()) {
            $individual->updateFact($cible->id(), $gedcom, true);
        }
    }

    /**
     * retire d'un bloc « 1 RESI » ses sous-étiquettes de coordonnées
     * (ADDR et ses continuations de niveau 3, PHON, EMAIL, POST, CITY,
     * CTRY, ADR1, ADR2, STAE, STAL), en conservant le reste (DATE, PLAC…).
     */
    private function resiSansCoordonnees(string $gedcom): string
    {
        $lignes    = [];
        $dans_addr = false;

        foreach (explode("\n", str_replace("\r", '', $gedcom)) as $line) {
            if (preg_match('/^2 (ADDR|PHON|EMAIL)( |$)/', $line) === 1) {
                $dans_addr = str_starts_with($line, '2 ADDR');
                continue;
            }

            if ($dans_addr && preg_match('/^3 /', $line) === 1) {
                continue;
            }

            $dans_addr = false;

            if (preg_match('/^2 (POST|CITY|CTRY|STAE|STAL|ADR1|ADR2)( |$)/', $line) === 1) {
                continue;
            }

            $lignes[] = $line;
        }

        return implode("\n", $lignes);
    }

    /**
     * construit les sous-étiquettes de coordonnées d'un « 1 RESI »
     * (GEDCOM 5.5, niveau 2/3) depuis les champs du formulaire
     * (plusieurs lignes d'adresse = 3 CONT). Chaîne vide si tout est vide.
     *
     * @param array{adresse:string, postal:string, ville:string, pays:string, telephone:string, courriel:string} $contacts
     */
    private function contactResiSubGedcom(array $contacts): string
    {
        $lignes = array_values(array_filter(
            array_map(fn (string $l): string => $this->contactCleanValue($l), preg_split('/\R/', $contacts['adresse']) ?: []),
            static fn (string $l): bool => $l !== '',
        ));

        $postal    = $this->contactCleanValue($contacts['postal']);
        $ville     = $this->contactCleanValue($contacts['ville']);
        $pays      = $this->contactCleanValue($contacts['pays']);
        $telephone = $this->contactCleanValue($contacts['telephone']);
        $courriel  = $this->contactCleanValue($contacts['courriel']);

        if ($lignes === [] && $postal === '' && $ville === '' && $pays === '' && $telephone === '' && $courriel === '') {
            return '';
        }

        $first  = array_shift($lignes);
        $gedcom = '2 ADDR' . ($first !== null && $first !== '' ? ' ' . $first : '');

        foreach ($lignes as $ligne) {
            $gedcom .= "\n3 CONT " . $ligne;
        }

        foreach (['POST' => $postal, 'CITY' => $ville, 'CTRY' => $pays] as $tag => $value) {
            if ($value !== '') {
                $gedcom .= "\n3 " . $tag . ' ' . $value;
            }
        }

        if ($telephone !== '') {
            $gedcom .= "\n2 PHON " . $telephone;
        }

        if ($courriel !== '') {
            $gedcom .= "\n2 EMAIL " . $courriel;
        }

        return $gedcom;
    }

    /**
     * valeur GEDCOM sûre (pas de retour à la ligne ni de
     * caractère de contrôle).
     */
    private function contactCleanValue(string $value): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);
        $value = strip_tags($value);

        return trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '');
    }

    /**
     * @return array{0: array<int,array<string,mixed>>, 1: int}
     */
    private function buildAnnuaire(Tree $tree, string $mode): array
    {
        $current_year = (int) date('Y');

        $xrefs_of = DB::table('individuals')->where('i_file', '=', $tree->id())->pluck('i_id');

        // Vivants avec/sans coordonnées (les très jeunes enfants sont écartés).
        $with    = [];
        $without = [];

        foreach ($xrefs_of as $xref) {
            $xref = (string) $xref;
            $person = Registry::individualFactory()->make($xref, $tree);

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                continue;
            }

            $visible_gedcom = $this->visibleFactsGedcom($person, ['BIRT', 'DEAT', 'RESI', 'ADDR', 'PHON', 'EMAIL']);
            $status = $this->livingStatus($visible_gedcom, $current_year);

            if (!$status['living'] || $status['age'] < 0 || $status['age'] < self::ANNUAIRE_MIN_AGE) {
                continue;
            }

            $contact_info = $this->annuaireContactFromGedcom($visible_gedcom);

            $addr_parts = $this->annuaireAddressParts($contact_info['addr_block']);

            $contact = [
                'phone' => $contact_info['phone'],
                'email' => $contact_info['email'],
                'addr'  => $contact_info['addr_block'] !== '' ? $this->annuaireAddressText($contact_info['addr_block']) : '',
            ];

            $nm = $this->nameData($person);

            $cell = [
                'xref'  => $xref,
                'name'  => $nm['full'] !== '' ? $nm['full'] : e($xref),
                'url'   => $this->frontControllerPrefix() . '%2Ftree%2F' . rawurlencode($tree->name()) . '%2Findividual%2F' . rawurlencode($xref),
                'age'   => $status['age'],
                'phone' => e($contact['phone']),
                'email' => $contact['email'] !== ''
                    ? '<a href="mailto:' . e($contact['email']) . '">' . e($contact['email']) . '</a>'
                    : '',
                'addr'  => $contact['addr'],
                // valeurs brutes (pré-remplissage du formulaire
                // d'édition) et droit de modifier ces coordonnées.
                'raw' => [
                    'adresse'   => implode("\n", $addr_parts['lines']),
                    'postal'    => $addr_parts['postal'],
                    'ville'     => $addr_parts['ville'],
                    'pays'      => $addr_parts['pays'],
                    'telephone' => $contact['phone'],
                    'courriel'  => $contact['email'],
                ],
                'editable' => $this->canEditContact($tree, $xref),
            ];

            if ($contact['phone'] === '' && $contact['email'] === '' && $contact['addr'] === '') {
                $without[$xref] = ['sort' => $nm['surn'] . ' ' . $nm['givn'], 'cell' => $cell];
            } else {
                $with[$xref] = ['sort' => $nm['surn'] . ' ' . $nm['givn'], 'cell' => $cell];
            }
        }

        /* ------- Mode « vivants sans coordonnées, à relancer » ------- */

        if ($mode === 'missing') {
            $rows = array_values($without);

            usort($rows, static fn (array $a, array $b): int => strcasecmp($a['sort'], $b['sort']));

            return [$rows, count($with) + count($without)];
        }

        /* ------- Mode « une ligne par couple » ------- */

        if ($mode === 'couple') {
            $family_of = [];
            foreach (DB::table('link')
                ->where('l_file', '=', $tree->id())
                ->whereIn('l_type', ['HUSB', 'WIFE'])
                ->get(['l_type', 'l_from', 'l_to']) as $r) {
                $family_of[(string) $r->l_to][(string) $r->l_type] = (string) $r->l_from;
            }

            $rows = [];

            foreach ($family_of as $members) {
                $husb = $members['HUSB'] ?? '';
                $wife = $members['WIFE'] ?? '';

                // Couple = les deux époux vivants ET présents dans l'annuaire
                // (avec coordonnées ou à relancer) ; les autres cas sont
                // couverts par le mode « une ligne par personne ».
                if ($husb === '' || $wife === '' || !isset($with[$husb]) || !isset($with[$wife])) {
                    continue;
                }

                $rows[] = [
                    'sort'    => $with[$husb]['sort'],
                    'members' => [$with[$husb]['cell'], $with[$wife]['cell']],
                ];
            }

            usort($rows, static fn (array $a, array $b): int => strcasecmp($a['sort'], $b['sort']));

            return [$rows, count($with) + count($without)];
        }

        /* ------- Mode « une ligne par personne » (avec coordonnées) ------- */

        $rows = array_values($with);

        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['sort'], $b['sort']));

        return [$rows, count($with) + count($without)];
    }

    /* ---------------------------------------------------------------------
     * PIED DE PAGE
     * ------------------------------------------------------------------ */

    /**
     * Pied de page affiché en bas de chaque page : les liens sur la même
     * ligne que « Politique de confidentialité », séparés par des puces
     * médianes (voir headContent). Les liens « Histoire anecdotique » et
     * « Fiche de renseignement » viennent désormais des pages guidées
     * marquées « pied de page » (admin des pages guidées), plus de lien
     * codé en dur. Le lien « Statistiques » est optionnel, réglable dans
     * l'administration (préférences ppds_footer_stats_url/_label).
     */
    public function getFooter(ServerRequestInterface $request): string
    {
        // v1.1.13 : passe par les constantes (préférences lues « en dur » avant).
        $stats_url   = (string) $this->getPreference(self::PREF_STATS_URL, '');
        $stats_label = (string) $this->getPreference(self::PREF_STATS_LABEL, 'Statistiques');
        $tree_emoji  = "\u{1F33F}"; // 🌿 (ou "\u{1F333}" pour 🌳)

        $stats_html = '';
        if ($stats_url !== '' && $this->isSafeHttpUrl($stats_url)) {
            $stats_html = '<span class="ppds-footer-stats" style="display:inline-flex;align-items:center;gap:.35rem;">'
                . '<a href="' . e($stats_url) . '" rel="noopener">' . e(I18N::translate($stats_label)) . '</a>'
                . '</span>';
        }

        $pages_items = [];
        $tree = $request->getAttribute('tree');

        // Détection de la fiche individu compatible avec les URL « ugly »
        // de webtrees : index.php?route=/tree/{tree}/individual/{xref}/...
        // Le chemin PSR peut rester /index.php ; on lit donc le paramètre route.
        $individual_title_script = '';
        $query_params = $request->getQueryParams();
        $route_path = $query_params['route'] ?? '';
        $xref = null;

        // Selon le serveur et le format d'URL, le paramètre peut être décodé
        // zéro, une ou plusieurs fois. On normalise sans toucher au XREF.
        if (is_string($route_path)) {
            $normalized_route = $route_path;
            for ($decode = 0; $decode < 3; $decode++) {
                if (preg_match('~/individual/([^/?#]+)(?:/|$)~', $normalized_route, $matches) === 1) {
                    $xref = rawurldecode($matches[1]);
                    break;
                }
                $decoded_route = rawurldecode($normalized_route);
                if ($decoded_route === $normalized_route) {
                    break;
                }
                $normalized_route = $decoded_route;
            }
        }

        if ($xref === null) {
            // Repli sur les attributs de requête si webtrees les fournit.
            $candidate_xref = $request->getAttribute('xref');
            if (is_string($candidate_xref) && $candidate_xref !== '') {
                $xref = $candidate_xref;
            }
        }

        if (is_string($xref) && $xref !== '' && $tree instanceof Tree) {
            $person = Registry::individualFactory()->make($xref, $tree);

            if ($person instanceof Individual && $person->canShow() && $person->canShowName()) {
                $is_sourced = $this->hasSourceCitation($person);
                $symbol = $is_sourced ? '●' : '○';
                $label = $is_sourced
                    ? 'Individu sourcé : au moins une citation de source est présente'
                    : 'Individu non sourcé : aucune citation de source détectée';
                $class = $is_sourced ? 'ppds-source-indicator-yes' : 'ppds-source-indicator-no';
                $individual_title_script = '<style>'
                    . '.ppds-individual-title-source{display:inline-block;width:1em;margin-right:.32em;'
                    . 'font-size:.82em;line-height:1;text-align:center;vertical-align:.08em;}'
                    . '.ppds-individual-title-source.ppds-source-indicator-yes{color:#218342;}'
                    . '.ppds-individual-title-source.ppds-source-indicator-no{color:#c43d35;}'
                    . '</style><script>(function(){'
                    . 'function addSourceMark(){'
                    . 'var title=document.querySelector("h1.wt-page-title, h2.wt-page-title, .wt-page-title h1, .wt-page-title h2");'
                    . 'if(!title||title.querySelector(".ppds-individual-title-source"))return;'
                    . 'var mark=document.createElement("span");'
                    . 'mark.className="ppds-individual-title-source ' . $class . '";'
                    . 'mark.textContent=' . json_encode($symbol, JSON_UNESCAPED_UNICODE) . ';'
                    . 'mark.title=' . json_encode($label, JSON_UNESCAPED_UNICODE) . ';'
                    . 'mark.setAttribute("aria-label",' . json_encode($label, JSON_UNESCAPED_UNICODE) . ');'
                    . 'title.insertBefore(mark,title.firstChild);'
                    . '}'
                    . 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",addSourceMark);}'
                    . 'else{addSourceMark();}'
                    . '})();</script>';
            }
        }

        if ($tree instanceof Tree) {
            foreach ($this->pagesList() as $page) {
                if ($page['placement'] !== 'footer') {
                    continue;
                }

                if (!$this->pageVisible($page)) {
                    continue;
                }

                $pages_items[] = '<a href="' . e($this->pageUrl($tree, $page)) . '"'
                    . ($page['title'] !== $page['menu'] ? ' title="' . e($page['title']) . '"' : '')
                    . '>' . e($page['menu']) . '</a>';
            }
        }

        $pages_html = '';
        if ($pages_items !== []) {
            $pages_html = '<div class="wt-footer wt-footer-pages text-center my-1" style="display:block;clear:both;">'
                . implode(' ' . $tree_emoji . ' ', $pages_items)
                . '</div>';
        }

        if ($stats_html === '' && $pages_html === '') {
            return $individual_title_script;
        }

        $reference_html = '<div class="wt-footer ppds-footer-reference text-center my-1" style="display:block;clear:both;width:100%;">'
            . '<strong>Notre arbre de référence demeure celui présenté sur ce site ; les versions reproduites ailleurs ne sont pas nécessairement actualisées.</strong>'
            . '</div>';

        $emoji_json = (string) json_encode(' ' . $tree_emoji . ' ', JSON_UNESCAPED_UNICODE);

        $script = <<<JS
<script>
(function () {
  var SEP = {$emoji_json};
  var SEP_TRIM = SEP.trim();

  function alignFooter() {
    if (document.getElementById('ppds-single-footer-line')) { return; }

    var footer = document.querySelector('footer, .wt-footer-container');
    if (!footer) { return; }

    var links = Array.prototype.slice.call(footer.querySelectorAll('a')).filter(function (a) {
      var txt = (a.textContent || '').trim();
      return txt === 'Politique de confidentialité'
        || txt === 'Statistiques'
        || txt === 'module webtrees ppds'
        || a.closest('.ppds-footer-stats, .wt-footer-pages');
    });

    if (links.length < 2) { return; }

    // Supprime les éventuels séparateurs orphelins déjà présents dans le pied de page
    Array.prototype.slice.call(footer.querySelectorAll('span')).forEach(function (sp) {
      if (!sp.closest('#ppds-single-footer-line') && (sp.textContent || '').trim() === SEP_TRIM) {
        sp.remove();
      }
    });

    var bar = document.createElement('div');
    bar.id = 'ppds-single-footer-line';
    bar.style.cssText = 'display:flex;flex-wrap:nowrap;align-items:center;justify-content:center;gap:.45rem;white-space:nowrap;max-width:100%;overflow-x:auto;margin:.25rem 0;';

    links.forEach(function (a, idx) {
      if (idx > 0) {
        var sep = document.createElement('span');
        sep.textContent = SEP_TRIM;
        sep.style.cssText = 'white-space:nowrap;flex-shrink:0;';
        bar.appendChild(sep);
      }
      a.style.whiteSpace = 'nowrap';
      a.style.flexShrink = '0';
      bar.appendChild(a);
    });

    var ref = footer.querySelector('.ppds-footer-reference');
    if (ref && ref.parentNode) {
      ref.parentNode.insertBefore(bar, ref);
    } else {
      footer.prepend(bar);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', alignFooter);
  } else {
    alignFooter();
  }
})();
</script>
JS;

        return $individual_title_script . $stats_html . $pages_html . $reference_html . $script;
    }
    /**
     * Pages guidées marquées « menu horizontal » (placement = top) :
     * injectées à côté des menus natifs en fin de <body>.
     *
     * webtrees n'autorise qu'UN item de menu de premier niveau par module
     * (occupé par le menu déroulant PPDS) ; le contournement est un
     * déplacement DOM par JavaScript, comme les autres injections du module.
     * Le script ne fait rien si la barre de menu n'est pas trouvée (thème
     * non prévu) : dégradation silencieuse, la page reste dans le menu PPDS.
     */
    public function bodyContent(): string
    {
        $html = '';

        // Plein écran visuel (CSS) automatique sur l'éventail quand ?ppds_fullscreen=1 est présent
        $html .= <<<'JS'
<script>
(function () {
  if (!/[?&]ppds_fullscreen=1(?:&|$)/.test(location.search)) { return; }

  function appliquerPleinEcranCss() {
    if (document.getElementById('ppds-fan-fullpage-css')) { return true; }
    var target = document.querySelector('.wt-fan-chart, .fan-chart, #webtrees-fan-chart, svg');
    if (!target) { return false; }

    var st = document.createElement('style');
    st.id = 'ppds-fan-fullpage-css';
    st.textContent =
      'header,nav,footer,.wt-footer-container,.wt-breadcrumbs,.navbar,form,.wt-page-title,.btn,.btn-group,.form-select,.wt-chart-options,.wt-fan-chart-controls{display:none!important;}' +
      'html,body{margin:0!important;padding:0!important;width:100%!important;height:100%!important;overflow:auto!important;}' +
      '.container,.container-fluid,.wt-main-container,.wt-main-content,#content,main{max-width:100%!important;width:100%!important;margin:0!important;padding:0!important;}' +
      '.wt-fan-chart,.fan-chart,#webtrees-fan-chart{width:100vw!important;min-height:100vh!important;margin:0 auto!important;}' +
      'svg{width:100%!important;height:auto!important;display:block;margin:0 auto!important;}';
    document.head.appendChild(st);
    return true;
  }

  var essais = 0;
  function tenter() {
    essais++;
    if (!appliquerPleinEcranCss() && essais < 30) {
      setTimeout(tenter, 250);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', tenter);
  } else {
    tenter();
  }
})();
</script>
JS;

        // DÉLÉGATION GLOBALE : tout élément [data-ppds-mail] (adresse en
        // base64) assemble son mailto AU CLIC. L'adresse en clair ne figure
        // jamais dans le HTML — les robots qui ne lisent que le code source
        // ne peuvent pas la moissonner.
        $html .= '<script>';
        $html .= '(function () {';
        $html .= '  document.addEventListener("click", function (e) {';
        $html .= '    var el = e.target.closest("[data-ppds-mail]");';
        $html .= '    if (!el) return;';
        $html .= '    e.preventDefault();';
        $html .= '    try { location.href = "mailto:" + atob(el.getAttribute("data-ppds-mail")); } catch (err) {}';
        $html .= '  });';
        $html .= '})();';
        $html .= '</script>';

        // MP3 téléversé : joué UNE SEULE FOIS, au PREMIER CLIC du visiteur
        // (les navigateurs interdisent le son sans interaction). Le souvenir
        // « déjà joué » est mémorisé dans le navigateur (sessionStorage,
        // clé versionnée par le fichier) — un nouveau MP3 sera rejoué.
        $mp3_url = $this->mp3Url();

        if ($mp3_url !== '') {
            $mp3_json = (string) json_encode(
                $mp3_url,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            );

            $html .= '<script>';
            $html .= '(function () {';
            $html .= '  var CLE = "ppds-mp3-joue-" + ' . $mp3_json . ';';
            $html .= '  function premierClic() {';
            $html .= '    document.removeEventListener("click", premierClic);';
            $html .= '    try {';
            $html .= '      if (window.sessionStorage.getItem(CLE)) return;';
            $html .= '      window.sessionStorage.setItem(CLE, "1");';
            $html .= '      var audio = new Audio(' . $mp3_json . ');';
            $html .= '      audio.volume = 0.5;';
            $html .= '      audio.play().catch(function () {});';
            $html .= '    } catch (e) {}';
            $html .= '  }';
            $html .= '  document.addEventListener("click", premierClic);';
            $html .= '})();';
            $html .= '</script>';
        }

        // Mail de contact PPDS renseigné : le lien natif du pied de page
        // webtrees (« Pour toute question, contacter l'administrateur »)
        // est réencablé : adresse ENCODÉE en attribut, mailto assemblé au
        // clic par le script délégué ci-dessus. Le lien natif a DEUX
        // formes selon l'état de connexion : « message-compose » (membre)
        // et « /contact&to= » (visiteur) — les deux sont couverts.
        // Sans mail configuré : le lien natif est conservé.
        $mailto_footer = $this->contactMailto();

        if ($mailto_footer !== '') {
            $b64_mail = (string) json_encode(base64_encode($this->contactEmail()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

            $html .= '<script>';
            $html .= '(function () {';
            $html .= '  function appliquer() {';
            $html .= '    var mail = ' . $b64_mail . ';';
            $html .= '    document.querySelectorAll(\'a[href*="message-compose"], a[href*="%2Fcontact&to="]\').forEach(function (a) {';
            $html .= '      a.setAttribute("data-ppds-mail", mail);';
            $html .= '      a.removeAttribute("href");';
            $html .= '      a.style.cursor = "pointer";';
            $html .= '    });';
            $html .= '  }';
            $html .= '  if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", appliquer); } else { appliquer(); }';
            $html .= '})();';
            $html .= '</script>';
        }

        // Pages guidées marquées « menu horizontal » (placement = top).
        $items = [];

        foreach ($this->pagesList() as $page) {
            if ($page['placement'] !== 'top') {
                continue;
            }

            if (!$this->pageVisible($page)) {
                continue;
            }

            $items[] = [
                'p'     => $page['index'],
                'label' => $page['menu'],
                'title' => $page['title'],
            ];
        }

        if ($items !== []) {
            $json = (string) json_encode($items, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

            $html .= '<script type="application/json" id="ppds-top-pages">' . $json . '</script>';
            $html .= '<script>';
            $html .= '(function () {';
            $html .= "  var data = document.getElementById('ppds-top-pages');";
            $html .= '  if (!data) return;';
            $html .= '  var items;';
            $html .= "  try { items = JSON.parse(data.textContent); } catch (e) { return; }";
            $html .= '  function trouverArbre() {';
            $html .= "    var m = decodeURIComponent(location.search).match(/tree=([^&\\s]+)/);";
            $html .= "    if (m) return m[1];";
            $html .= "    var liens = document.querySelectorAll('a[href*=\"route=\"]');";
            $html .= '    for (var i = 0; i < liens.length; i++) {';
            $html .= '      var h = liens[i].getAttribute("href");';
            $html .= '      try { h = decodeURIComponent(h); } catch (e) {}';
            $html .= "      var mm = h.match(/tree\\/([^\\/]+)\\//);";
            $html .= '      if (mm) return mm[1];';
            $html .= '    }';
            $html .= "    return '';";
            $html .= '  }';
            $html .= "  var tree = trouverArbre();";
            $html .= '  var basePath = ' . (string) json_encode($this->webtreesBasePath(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';';
            $html .= "  if (tree === '') return;";
            $html .= "  var ul = document.querySelector('ul.nav.navbar-nav')";
            $html .= "        || document.querySelector('.wt-header-menu ul.nav')";
            $html .= "        || document.querySelector('nav ul.nav');";
            $html .= '  if (!ul) return;';
            $html .= '  items.forEach(function (it) {';
            $html .= "    var li = document.createElement('li');";
            $html .= "    li.className = 'nav-item menu-icone-ppds';";
            $html .= "    var a = document.createElement('a');";
            $html .= "    a.className = 'nav-link';";
            $html .= '    a.textContent = it.label;';
            $html .= "    if (it.title && it.title !== it.label) { a.title = it.title; }";
            $html .= "    a.href = basePath + 'index.php?route=' + encodeURIComponent('/tree/' + tree + '/ppds-page/' + it.p);";
            $html .= '    li.appendChild(a);';
            $html .= '    ul.appendChild(li);';
            $html .= '  });';
            $html .= '})();';
            $html .= '</script>';
        }

        return $html;
		
		    }

    /**
     * CSS du pied de page : liens en ligne, séparés par une puce « · ».
     */
    public function headContent(): string
    {
        // CSS et JS du module (accueil, records, infobulles) servis par des
        // routes dédiées : fichiers séparés dans resources/css/ et resources/js/.
        // Le paramètre &v= (version du module) force le navigateur à
        // re-télécharger les fichiers à chaque mise à jour du module.
        // (& et non ? : l'URL de route() contient déjà ?route=...)
        $v = '&v=' . self::VERSION;

        // Favicon téléversé : balise <link rel="icon"> émise dans le <head>
        // (elle prime sur le /favicon.ico par défaut). URL directe sous
        // modules_v4/ppds/public/ — compatible pages perso Free.
        $favicon_head = '';
        $favicon_url  = $this->faviconUrl();

        if ($favicon_url !== '') {
            $ext          = (string) $this->getPreference(self::PREF_FAVICON_EXT, '');
            $type         = self::FAVICON_EXTENSIONS[$ext] ?? '';

            if ($type === '') {
                $favicon_url = '';
            }
            $favicon_head = '<link rel="icon" href="' . e($favicon_url) . '"'
                . ($type !== '' ? ' type="' . $type . '"' : '') . '>';
            // webtrees émet aussi ses favicons par défaut (favicon-32.png,
            // favicon-192.png, apple-touch-icon) : le navigateur pourrait
            // les préférer au nôtre. On les RETIRE du DOM quand un favicon
            // PPDS est défini (les liens natifs sont identifiés par leur
            // chemin public/ ou la route apple-touch-icon).
            $favicon_head .= '<script>';
            $favicon_head .= '(function () {';
            $favicon_head .= '  function retirer() {';
            $favicon_head .= '    document.querySelectorAll(\'link[rel*="icon"]\').forEach(function (l) {';
            $favicon_head .= '      var h = l.getAttribute("href") || "";';
            $favicon_head .= '      if (h.indexOf("modules_v4/") === -1) { l.parentNode.removeChild(l); }';
            $favicon_head .= '    });';
            $favicon_head .= '  }';
            $favicon_head .= '  if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", retirer); } else { retirer(); }';
            $favicon_head .= '})();';
            $favicon_head .= '</script>';
        }

        // URL explicites : la résolution route(nom) a échoué en production
        // (RouteNotFound « ppds-css ») même module booté — on ne s'y fie plus.
        $css_link = '<link rel="stylesheet" href="' . e($this->frontControllerPrefix() . rawurlencode(self::ROUTE_CSS_URL)) . $v . '">'
            . '<script src="' . e($this->frontControllerPrefix() . rawurlencode(self::ROUTE_JS_URL)) . $v . '" defer></script>';

        // Bandeau téléversé : AFFICHAGE AUTOMATIQUE — si une
        // image a été téléversée (Réglages du site), elle devient le
        // bandeau de l'en-tête (zone du logo) sur le thème ppds ;
        // sinon, la zone logo reste masquée (rien ne s'affiche).
        // Le body porte la classe du thème actif (wt-theme-_ppds_…).
        $banner = $this->bannerUrl();

        if ($banner !== '') {
            // Dimensions réelles de l'image : le bandeau est affiché ENTIer
            // (pas de recadrage), à largeur totale, aux proportions exactes
            // du fichier (aspect-ratio). Repli : cover si lisible pas possible.
            $file = $this->bannerDir() . 'banner.' . (string) $this->getPreference(self::PREF_BANNER_EXT, '');
            $size = is_file($file) ? @getimagesize($file) : false;
            $ratio = is_array($size) && ($size[0] ?? 0) > 0 && ($size[1] ?? 0) > 0
                ? 'width:100%;aspect-ratio:' . (int) $size[0] . '/' . (int) $size[1] . ';min-height:0;'
                : 'min-height:120px;';

            $other_theme_css = '<style>'
                . 'body.wt-theme-_ppds_ .wt-site-logo{display:block!important;'
                . 'background:url("' . e($banner) . '") center top / 100% 100% no-repeat;'
                . $ratio . '}'
                // Pas de logo webtrees ni de titre de l'arbre en
                // surimpression sur le bandeau. Le logo du thème est
                // dessiné par le pseudo-élément ::after de .wt-site-logo
                // (content: var(--fa-logo-url)) ; le titre est rendu
                // INVISIBLE (et non retiré) pour préserver l'alignement
                // des colonnes de l'en-tête (recherche, thème, etc.).
                . 'body.wt-theme-_ppds_ .wt-site-logo::after{content:none!important;}'
                . 'body.wt-theme-_ppds_ .wt-site-logo img{display:none!important;}'
                . 'body.wt-theme-_ppds_ .wt-site-title{visibility:hidden!important;}'
                . '</style>';
        } else {
            $other_theme_css = <<<'CSS'
<style>
body.wt-theme-_ppds_ .wt-site-logo {
    display: none !important;
}
</style>
CSS;
        }

        return $favicon_head . $css_link . $other_theme_css . <<<'CSS'
<style>
.wt-footers {
    text-align: center;
}
/* Pied de page sur TROIS LIGNES :
   1) « Pour toute question, contacter l'administrateur … » seul ;
   2) confidentialité + statistiques + pages PPDS en ligne ;
   3) la note de référence (div.ppds-footer-reference, déjà en bloc).
   Les liens viennent de blocs core distincts, chacun dans sa propre
   div.wt-footer : on les met en ligne, SAUF le bloc contact (identifié
   par son lien message-compose / /contact&to= / data-ppds-mail), qui
   prend la première ligne à lui tout seul. */
.wt-footers .wt-footer {
    display: inline-block;
    margin: 0.25rem 0;
}
.wt-footers .wt-footer:has(a[href*="message-compose"]),
.wt-footers .wt-footer:has(a[href*="%2Fcontact&to="]),
.wt-footers .wt-footer:has(a[data-ppds-mail]) {
    display: block;
    width: 100%;
}
.wt-footers .wt-footer-privacy-policy,
.wt-footers .wt-footer-histoire a {
    display: inline-block;
    margin: 0.25rem 0;
}
.wt-footers .wt-footer-histoire a + a::before {
    content: "\00B7"; /* puce médiane entre les deux liens */
    margin: 0 0.6rem;
}
.ppds-footer-reference {
    font-size: 0.9rem;
}
</style>
CSS;
    }

 

    /**
     * Réponse statique générique : sert un fichier du dossier resources/
     * du module avec le bon Content-Type (le module est son propre serveur
     * de fichiers, pas de dépendance à la réécriture d'URL de l'hébergeur).
     */
    private function staticResponse(string $relative_path, string $content_type): ResponseInterface
    {
        $file = __DIR__ . '/resources/' . $relative_path;

        if (!is_file($file)) {
            throw new HttpNotFoundException('Ressource ppds introuvable : ' . $relative_path);
        }

        return response((string) file_get_contents($file))
            ->withHeader('Content-Type', $content_type)
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }

    public function description(): string
    {
        return 'Poupard Personal Data System, Module tout-en-un <br> Théme , bloc personalisable, Annuaire, etc ...';
    }

    public function customModuleAuthorName(): string
    {
        return 'Projet personnel';
    }

    public function customModuleVersion(): string
    {
        return self::VERSION;
    }

    public function isTreeBlock(): bool
    {
        return true;
    }

    public function isUserBlock(): bool
    {
        return false;
    }

    public function loadAjax(): bool
    {
        return false;
    }

    /* ---------------------------------------------------------------------
     * BLOC
     * ------------------------------------------------------------------ */

    /* ---------------------------------------------------------------------
     * REPÉRAGE DES INDIVIDUS DOCUMENTÉS
     * ------------------------------------------------------------------ */

    /**
     * Vrai si le GEDCOM de l'individu contient au moins une citation SOUR.
     * Le GEDCOM complet de l'individu comprend les citations directement
     * rattachées à la personne ainsi que celles de ses faits/événements.
     * Les notes et médias seuls ne sont volontairement pas considérés
     * comme des sources.
     */
    private function hasSourceCitation(Individual $individual): bool
    {
        // Citations de l'individu et de ses faits/événements personnels.
        if (preg_match('/^\d+ SOUR(?:\s|$)/m', $individual->gedcom()) === 1) {
            return true;
        }

        // Les mariages sont portés par les fiches FAM dans GEDCOM : on
        // vérifie donc aussi les familles où cet individu est conjoint.
        foreach ($individual->spouseFamilies() as $family) {
            if (preg_match('/^\d+ SOUR(?:\s|$)/m', $family->gedcom()) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Petit indicateur placé immédiatement devant le nom de l'individu. */
    private function sourceIndicatorHtml(Individual $individual): string
    {
        if ($this->hasSourceCitation($individual)) {
            return '<span class="ppds-source-indicator ppds-source-indicator-yes" title="Individu sourcé : au moins une citation de source est présente" aria-label="Individu sourcé">●</span>';
        }

        return '<span class="ppds-source-indicator ppds-source-indicator-no" title="Individu non sourcé : aucune citation de source détectée" aria-label="Individu non sourcé">○</span>';
    }
	
	

    /** Badge documentaire réutilisable dans les panneaux PPDS. */
    private function sourceStatusHtml(Individual $individual): string
    {
        if ($this->hasSourceCitation($individual)) {
            return '<span class="ppds-source-badge ppds-source-yes" style="display:inline-block;padding:3px 8px;border-radius:12px;font-size:11px;font-weight:bold;color:#176b35;background:#e5f4e9;border:1px solid #9acdaa;" title="Au moins une citation de source est présente dans le GEDCOM">✓ SOURCÉ</span>';
        }

        return '<span class="ppds-source-badge ppds-source-no" style="display:inline-block;padding:3px 8px;border-radius:12px;font-size:11px;font-weight:bold;color:#766b5f;background:#f3eee7;border:1px solid #d8cbb9;" title="Aucune citation de source détectée dans le GEDCOM">○ NON SOURCÉ</span>';
    }

    /* ---------------------------------------------------------------------
     * BARRE LATÉRALE SOSA (remplace le module sosa20)
     * ------------------------------------------------------------------ */

    /** Titre affiché en haut de la barre latérale sur les fiches. */
    public function sidebarTitle(Individual $individual): string
    {
        return 'Numérotation Sosa';
    }

    /** Ordre d'affichage par défaut dans le panneau de contrôle. */
    public function defaultSidebarOrder(): int
    {
        return 9999;
    }

    private int $sidebar_order = 9999;

    public function getSidebarOrder(): int
    {
        return $this->sidebar_order;
    }

    public function setSidebarOrder(int $sidebar_order): void
    {
        $this->sidebar_order = $sidebar_order;
    }

    /**
     * Faits gérés par cette barre : aucun (rien à masquer de l'onglet
     * « Faits et évènements »).
     */
    public function supportedFacts(): Collection
    {
        return new Collection();
    }

    /**
     * Y a-t-il quelque chose à afficher pour cet individu ?
     * (Sert aussi à replier proprement la barre quand le module ne peut
     * pas calculer les numéros.)
     */
    public function hasSidebarContent(Individual $individual): bool
    {
        // Le panneau doit aussi exister pour les individus hors lignée Sosa,
        // afin d'afficher leur statut documentaire SOURCÉ / NON SOURCÉ.
        return true;
    }

    /**
     * Contenu de la barre latérale : numéro Sosa et génération de la
     * personne affichée, calculés à la volée depuis la racine de l'arbre.
     * Signature webtrees 2.2 : Individual seul (l'arbre vient de l'individu).
     */
    public function getSidebarContent(Individual $individual): string
    {
        $tree = $individual->tree();
        $map  = $this->sosaNumbersOfRoot($tree);
        $html = '';

        // Statut documentaire : citations GEDCOM attachées à l'individu
        // ou à l'un de ses faits/événements (sans modifier les données).
        $html .= $this->sourceStatusHtml($individual);

        if ($map === []) {
            return $html;
        }

        $number = $map[$individual->xref()] ?? null;

        if ($number === null) {
            // Pas un ancêtre direct du de cujus (conjoint, collatéral…).
            return $html . '<p class="ppds-sosa-sidebar-hint">Pas dans la lignée directe du de cujus.</p>';
        }

        // Le numéro Sosa encode le chemin : sa longueur binaire = génération.
        $generation = strlen(decbin($number));
        $path       = decbin($number); // 1 = père, 0 = mère (lecture L→R)

        $html .= '<div class="ppds-sosa-sidebar">';
        $html .= '<div class="ppds-sosa-sidebar-main"><span class="ppds-sosa-sidebar-label">Sosa</span> <strong>' . I18N::number($number) . '</strong></div>';
        $html .= '<div class="ppds-sosa-sidebar-gen">Génération <strong>' . I18N::number($generation) . '</strong></div>';
        $html .= '<div class="ppds-sosa-sidebar-path">Chemin : ' . e($path) . '</div>';
        $html .= '</div>';

        return $html;
    }

    /**
     * Carte xref → numéro Sosa des ancêtres de la racine de l'arbre
     * (cache statique par arbre : la barre latérale est rendue sur chaque
     * page de fiche, le calcul ne doit se faire qu'une fois par requête).
     */
    private function sosaNumbersOfRoot(Tree $tree): array
    {
        static $cache = [];

        if (isset($cache[$tree->id()])) {
            return $cache[$tree->id()];
        }

        $root = $this->resolveRoot($tree)['person'] ?? null;

        if ($root === null) {
            return $cache[$tree->id()] = [];
        }

        $people = $this->sosaAncestors($root, 30)['people'] ?? [];

        $map = [];
        foreach ($people as $number => $person) {
            $map[$person->xref()] = $number;
        }

        return $cache[$tree->id()] = $map;
    }

    /**
     * Contenu par défaut du mode « accueil » : le grand texte d'accueil
     * (identique à l'ancien bloc HTML de webtrees, jetons #...# et [[...]]
     * compris). Éditable dans les réglages de chaque exemplaire du bloc.
     */
    private const string ACCUEIL_HTML_DEFAULT = <<<'HTML'
<div class="accueil">
<h2>🌳 Bienvenue [[bienvenue-nom]] dans notre arbre familial</h2>

<p class="accueil-intro">Généalogie, du grec <em>genos</em> (origine) et <em>logos</em> (science).<br />
C'est la discipline qui a pour objet la recherche de l'origine et de la filiation des familles.</p>

<p>Dès notre premier âge, nous apprenons à reconnaître les personnages essentiels de notre vie : papa, maman, grands-pères, grands-mères, frères et sœurs. Il y a aussi ceux que nous appelons communément la famille (oncles, tantes, cousins, beaux-frères…) et, au-delà, tous les autres qui nous sont liés peu ou prou par le sang ou par le biais des alliances.</p>

<blockquote class="accueil-citation">
<p style="text-align:center">« Que vous soyez issu d'un brigand ou d'un noble,<br />
chaque ancêtre a laissé des traces uniques dans l'Histoire. »</p>
</blockquote>

<p>Quelques générations, de nombreuses alliances, et cela devient très rapidement une véritable toile d'araignée. Ce site veut et peut vous aider à distinguer ces personnages, à préciser les liens qui les unissent, à noter ce que vous savez d'eux, enfin à garder toutes les traces de chacun d'entre eux.</p>

<p class="accueil-maj">Notre arbre généalogique a été mis à jour le <strong>#gedcomUpdated#</strong>.</p>

<div id="branches">&nbsp;</div>

<hr class="accueil-sep" />
<div class="accueil-origines">
<div class="accueil-etiquette">🌱 Notre histoire commence en</div>

<div class="accueil-annee">#firstBirthYear#</div>

<div>avec <strong>#firstBirthName#</strong>, né(e) à <strong>#firstBirthPlace#</strong>,<br />
la naissance la plus ancienne jamais recensée — et l'arbre n'a cessé de grandir depuis.</div>

<div id="cb-naissance-media">&nbsp;</div>
</div>

<div class="accueil-chiffres">
<div id="cb-stats">&nbsp;</div>

<div id="cb-nuage-noms">&nbsp;</div>
</div>

<div class="accueil-encart accueil-naissance">
<p>🎉 <strong>Dernière naissance enregistrée</strong> : <strong>#lastBirthName#</strong>[[derniere-naissance]], un nouveau bourgeon, qui deviendra une nouvelle branche pour faire grandir l'arbre familial !</p>
</div>

<div class="accueil-deces accueil-encart">
<p>🕊️ Le feuillage de notre arbre s'éclaircit : une feuille vient de tomber, <strong>#lastDeathName#</strong>[[dernier-deces]]. Mais l'arbre garde la trace de chaque année de sa vie.</p>
</div>

<p>Au fil des générations, <strong>#totalChildren#</strong> enfants ont grandi dans ces foyers, soit en moyenne <strong>#averageChildren#</strong> par famille.</p>

<div class="accueil-encart accueil-famille">
<div id="cb-plus-grande-famille">&nbsp;</div>
</div>

<div class="accueil-encart accueil-mariages">
<h3>💞 Côté unions</h3>

<p><strong>#totalMarriages# mariages</strong> ont été scellés :</p>

<table class="accueil-duo">
	<tbody>
		<tr>
			<td>
			<div class="accueil-legende">Le premier mariage</div>
			<strong>#firstMarriage#</strong></td>
			<td>
			<div class="accueil-legende">Le plus récent</div>
			<strong>#lastMarriage#</strong></td>
		</tr>
	</tbody>
</table>
</div>

<div id="records">&nbsp;</div>

<p>⏳ L'espérance de vie moyenne dans la famille est de <strong>#averageLifespan# ans</strong>, toutefois, certains ont largement dépassé ce cap.</p>

<div class="rec-grille">
<div class="rec-f">
<div class="rec-age">#longestLifeFemaleAge# ans</div>

<div class="rec-titre">👵 Notre doyenne</div>
<strong>#longestLifeFemaleName#</strong></div>

<div class="rec-f" id="cb-record-vivante-f">&nbsp;</div>

<div class="rec-m">
<div class="rec-age">#longestLifeMaleAge# ans</div>

<div class="rec-titre">👴 Record masculin</div>
<strong>#longestLifeMaleName#</strong></div>

<div class="rec-m" id="cb-record-vivante-m">&nbsp;</div>
</div>

<div class="accueil-sources">🔎 Ces recherches s'appuient sur <strong>#totalSources# sources</strong> et <strong>#totalMedia#</strong> documents et photos archivés.</div>

<div class="accueil-merci">
<p>Merci à toutes celles et ceux qui contribuent à faire vivre cette mémoire !</p>

<p>Vous repérez une erreur, un oubli, un nom mal orthographié.<br />
Afin de compléter l'arbre, n'hésitez pas à nous [[contact-lien]], [[courrier]], [[telephone]].</p>

<p>Bonne visite, et merci d'avance pour votre aide précieuse ! 🍂</p>
</div>
</div>
HTML;

    /**
     * @param array<string,string> $config
     */
    public function getBlock(Tree $tree, int $block_id, string $context, array $config = []): string
    {
        // Un même module peut être ajouté PLUSIEURS FOIS sur la page
        // d'accueil : chaque exemplaire a ses propres réglages. Le réglage
        // « contenu » choisit ce que cet exemplaire affiche. Par défaut, un
        // bloc fraîchement ajouté n'affiche RIEN et invite à le configurer
        // (pas de carte intempestive sur la page publique).
        $contenu = $this->getBlockSetting($block_id, 'contenu', 'non-configure');

        // Valeur inattendue ou ancien mode « tout » (supprimé) : repasser
        // proprement en « à configurer ».
        if (!in_array($contenu, ['non-configure', 'carte', 'fiche', 'accueil'], true)) {
            $contenu = 'non-configure';
        }

        [$title, $content] = match ($contenu) {
            'non-configure' => ['Veuillez configurer ce bloc', Auth::check()
                ? '<div class="alert alert-info m-2">Bloc PPDS non configuré : ouvrez ses réglages et choisissez un « Contenu affiché » (texte d’accueil, carte, fiche…).</div>'
                : ''],
            'carte'   => ['Dispersion géographique', $this->mapSection($tree, $block_id)],
            'fiche'   => ['Votre fiche sur cet arbre', $this->visitorSummary($tree)],
            'accueil' => ['Bienvenue dans notre arbre familial', $this->accueilBlock($tree, $block_id)],
        };

        return view('modules/block-template', [
            'block'      => Str::kebab($this->name()),
            'id'         => $block_id,
            'config_url' => $this->configUrl($tree, $context, $block_id),
            'title'      => $title,
            'content'    => $content,
        ]);
    }

    /**
     * Bloc « accueil » : le grand texte d'accueil (éditable dans les
     * réglages du bloc), avec les jetons webtrees #totalIndividuals# etc.
     * remplacés par la classe Statistics nativement (comme le bloc HTML
     * de webtrees), puis les conteneurs remplis par le script d'injection
     * (cb-stats, nuage de noms, branches, records, jetons [[...]]) et le
     * marquage Sosa. L'éventail est ajouté en bas.
     */
    private function accueilBlock(Tree $tree, int $block_id): string
    {
        $html = $this->getBlockSetting($block_id, 'accueil_html', self::ACCUEIL_HTML_DEFAULT);

        // Jetons de réglages du site : [[lien-fiche]], [[mail-contact]].
        $html = $this->applySettingsTokens($html, $tree);

        try {
            // Jetons natifs webtrees (#totalIndividuals#, #firstBirthYear#…),
            // même mécanisme que le bloc HTML de webtrees.
            $html = Registry::container()->get(Statistics::class)->embedTags($html);
        } catch (\Throwable) {
            // En cas d'échec, les jetons restent tels quels (pas d'erreur fatale).
        }

        // v1.1.13 : le marquage Sosa ne cible que le conteneur .accueil ;
        // il n'est émis que si ce conteneur existe dans le HTML du bloc.
        $scripts = $this->homeInjectionScript($tree, $block_id, $html)
            . $this->fanChartScript($tree);

        if (str_contains($html, 'class="accueil"')) {
            $scripts = $this->sosaMarkerScript($tree) . $scripts;
        }

        return $html . $scripts;
    }

    public function editBlockConfiguration(Tree $tree, int $block_id): string
    {
        $contenu      = $this->getBlockSetting($block_id, 'contenu', 'non-configure');
        $accueil_html = $this->getBlockSetting($block_id, 'accueil_html', self::ACCUEIL_HTML_DEFAULT);
        $mode   = $this->getBlockSetting($block_id, 'mode', self::DEFAULT_MODE);
        $height = $this->getBlockSetting($block_id, 'height', self::DEFAULT_HEIGHT);

        $thanks          = $this->getBlockSetting($block_id, 'thanks', '');
        $contact_name    = $this->getBlockSetting($block_id, 'contact_name', '');
        $contact_address = $this->getBlockSetting($block_id, 'contact_address', '');
        $contact_phone   = $this->getBlockSetting($block_id, 'contact_phone', '');

        $contenus = [
            'non-configure' => 'Rien (à configurer)',
            'accueil' => 'Texte d’accueil + éventail (jetons #…# et conteneurs)',
            'carte'   => 'Carte de dispersion seule',
            'fiche'   => 'Votre fiche sur cet arbre (sommaire visiteur)',
        ];

        $modes = [
            'sosa'     => 'Ancêtres Sosa de la racine',
            'branches' => 'Descendants des branches (Sosa 8 à 15)',
            'both'     => 'Les deux (séries superposées)',
        ];

        return
            $this->selectRow('Contenu affiché par CE bloc', 'contenu', $contenus, $contenu) .
            '<div class="row mb-3">' .
            '<label class="col-form-label col-sm-4" for="ppds-accueil-html">Texte du mode « accueil »</label>' .
            '<div class="col-sm-8"><textarea class="form-control html-edit" id="ppds-accueil-html" name="accueil_html" rows="14" dir="ltr">' . e($accueil_html) . '</textarea>' .
            '<div class="form-text">Utilisé uniquement quand « Contenu affiché » = Texte d’accueil. Jetons webtrees #totalIndividuals#… (filtrés par confidentialité) et jetons PPDS [[individus-arbre]], [[familles-arbre]], [[generations-racine]], [[bienvenue-nom]], [[courrier]], [[telephone]]… (sans filtre) pris en charge.</div>' .
            '<button type="submit" class="btn btn-outline-secondary btn-sm mt-1" name="accueil_reset" value="1">Revenir au texte par défaut</button>' .
            '<div class="form-text">Ce bouton enregistre le formulaire et remet le texte d’accueil à son état d’origine.</div></div></div>' .
            '<h5 class="mt-4">Carte de dispersion</h5>' .
            $this->selectRow('Population cartographiée', 'mode', $modes, $mode) .
            '<div class="row mb-3">' .
            '<label class="col-form-label col-sm-4">Hauteur de la carte (px)</label>' .
            '<div class="col-sm-8"><input class="form-control" type="number" min="240" max="1200" name="height" value="' . e((string) (int) $height) . '"></div>' .
            '</div>' .
            '<h5 class="mt-4">Remerciements des branches</h5>' .
            '<div class="row mb-3"><label class="col-form-label col-sm-4" for="ppds-thanks">Une branche par ligne :<br>« numéro Sosa du père | texte ».<br>Une ligne sans numéro complète la précédente.</label>' .
            '<div class="col-sm-8"><textarea class="form-control" id="ppds-thanks" name="thanks" rows="8" dir="ltr">' . e($thanks) . '</textarea>' .
            '<div class="form-text">Les branches viennent automatiquement des ancêtres Sosa 8 à 15. ' . $this->branchesHelp($tree) .
            '<br>Exemple :<br><code>8 | Merci à toi<br>merci à moi<br><br>9 | Merci à vous<br><br>12 | Merci à nous</code> — la branche 8 affiche « Merci à toi merci à moi » (2e ligne sans numéro = suite), la 9 « Merci à vous », la 12 « Merci à nous ».</div></div></div>' .
            '<h5 class="mt-4">Contact (visible uniquement par les membres connectés)</h5>' .
            '<div class="row mb-3"><label class="col-form-label col-sm-4">Nom</label>' .
            '<div class="col-sm-8"><input class="form-control" type="text" name="contact_name" value="' . e($contact_name) . '"></div></div>' .
            '<div class="row mb-3"><label class="col-form-label col-sm-4">Adresse postale</label>' .
            '<div class="col-sm-8"><textarea class="form-control" name="contact_address" rows="3">' . e($contact_address) . '</textarea></div></div>' .
            '<div class="row mb-3"><label class="col-form-label col-sm-4">Téléphone</label>' .
            '<div class="col-sm-8"><input class="form-control" type="text" name="contact_phone" value="' . e($contact_phone) . '"></div></div>';
    }

    public function saveBlockConfiguration(ServerRequestInterface $request, int $block_id): void
    {
        $params = Validator::parsedBody($request);

        $mode   = $params->string('mode', self::DEFAULT_MODE);
        $height = Validator::parsedBody($request)->isBetween(240, 1200)->integer('height', 420);

        $contenu = $params->string('contenu', 'non-configure');

        $this->setBlockSetting($block_id, 'contenu', in_array($contenu, ['non-configure', 'carte', 'fiche', 'accueil'], true) ? $contenu : 'non-configure');

        // Bouton « Revenir au texte par défaut » : réinitialise l'accueil
        // au texte d'origine du module.
        $accueil = (string) ($request->getParsedBody()['accueil_reset'] ?? '') !== ''
            ? self::ACCUEIL_HTML_DEFAULT
            : $params->string('accueil_html', self::ACCUEIL_HTML_DEFAULT);
        $this->setBlockSetting($block_id, 'accueil_html', $accueil);
        $this->setBlockSetting($block_id, 'mode', in_array($mode, ['sosa', 'branches', 'both'], true) ? $mode : self::DEFAULT_MODE);
        $this->setBlockSetting($block_id, 'height', (string) $height);
        $this->setBlockSetting($block_id, 'thanks', trim($params->string('thanks', '')));
        $this->setBlockSetting($block_id, 'contact_name', trim($params->string('contact_name', '')));
        $this->setBlockSetting($block_id, 'contact_address', trim($params->string('contact_address', '')));
        $this->setBlockSetting($block_id, 'contact_phone', trim($params->string('contact_phone', '')));
    }

    /**
     * @param array<string,string> $options
     */
    private function selectRow(string $label, string $name, array $options, string $current): string
    {
        $html = '';

        foreach ($options as $value => $text) {
            $selected = $current === $value ? ' selected' : '';
            $html .= sprintf('<option value="%s"%s>%s</option>', e($value), $selected, e($text));
        }

        return '<div class="row mb-3">'
            . '<label class="col-form-label col-sm-4">' . e($label) . '</label>'
            . '<div class="col-sm-8"><select class="form-select" name="' . e($name) . '">' . $html . '</select></div>'
            . '</div>';
    }

    /* ---------------------------------------------------------------------
     * RACINE
     * ------------------------------------------------------------------ */

    /**
     * Individu Sosa 1 : surcharge éventuelle, sinon individu par défaut de l'arbre.
     *
     * @return array{person: Individual|null, error: string, requested: string}
     */
    /**
     * Lien vers les préférences de l'arbre (où se choisit l'individu par
     * défaut, racine de la carte, des lignées et de l'éventail).
     */
    private function treePreferencesLink(Tree $tree): string
    {
        return '<a href="' . e($this->frontControllerPrefix()) . '%2Ftree%2F' . rawurlencode($tree->name()) . '%2Fpreferences">préférences de l’arbre</a>';
    }

    private function resolveRoot(Tree $tree, string $override = ''): array
    {
        $requested = trim($override) !== ''
            ? trim($override)
            : trim((string) $tree->getPreference('PEDIGREE_ROOT_ID'));

        if ($requested === '') {
            return [
                'person'    => null,
                'error'     => 'La racine de la carte, des lignées et de l’éventail est l’individu par défaut de l’arbre.'
                    . ' Aucun individu par défaut n’est défini : choisissez-le dans les préférences de l’arbre ('
                    . $this->treePreferencesLink($tree) . ').',
                'requested' => '',
            ];
        }

        $xref = $this->resolveIndividualXref($tree, $requested);

        if ($xref === null) {
            return [
                'person'    => null,
                'error'     => 'L’individu ' . $this->escape($requested) . ' n’a pas été retrouvé dans cet arbre.',
                'requested' => $requested,
            ];
        }

        $person = Registry::individualFactory()->make($xref, $tree);

        if (!$person instanceof Individual || !$person->canShow()) {
            return [
                'person'    => null,
                'error'     => 'La fiche de l’individu de référence est introuvable ou non visible.',
                'requested' => $requested,
            ];
        }

        return ['person' => $person, 'error' => '', 'requested' => $requested];
    }

    /* ---------------------------------------------------------------------
     * CHOIX DE L'INDIVIDU PAR LE VISITEUR (v0.2.0)
     * ------------------------------------------------------------------ */

    /**
     * Formulaire « ma fiche » : nom, prénom, année de naissance.
     */
    /**
     * URL explicite du formulaire « Retrouvez votre fiche » (GET et POST,
     * même URL). On ne passe PAS par route(nom) : la résolution par nom a
     * échoué en production (RouteNotFound « ppds-choisir-post ») — l'URL
     * explicite index.php?route=... est le format validé sur ce serveur
     * (sans réécriture d'URL).
     */
    private function choisirUrl(Tree $tree): string
    {
        return $this->ppdsUrl(self::ROUTE_CHOISIR_URL, ['tree' => $tree->name()]);
    }

    /**
     * Répertoire public dans lequel webtrees est installé.
     * Exemples : /, /webtrees/, /squelettes/webtrees2/.
     * SCRIPT_NAME désigne le contrôleur frontal même lorsque les routes
     * webtrees sont réécrites par le serveur.
     */
    private function webtreesBasePath(): string
    {
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        $directory = dirname($script);

        if ($directory === '.' || $directory === '/' || $directory === '\\') {
            return '/';
        }

        return rtrim($directory, '/') . '/';
    }

    /**
     * Préfixe commun des URL explicites du contrôleur frontal webtrees.
     *
     * Aura Router reçoit le chemin de base de l'installation (par exemple
     * /squelettes/webtrees2/) dans son RouterContainer. Même en URL « ugly »
     * (?route=...), le chemin transmis dans le paramètre route doit donc
     * commencer par ce chemin de base. On l'ajoute ici une seule fois afin
     * que tous les liens PPDS construits avec ce préfixe soient cohérents.
     */
    private function frontControllerPrefix(): string
    {
        $base_path = $this->webtreesBasePath();
        $route_base = rtrim($base_path, '/');

        return $base_path . 'index.php?route=' . ($route_base === '' ? '' : rawurlencode($route_base));
    }

    /**
     * URL explicite d'une route PPDS, au format sans réécriture d'URL :
     * index.php?route=%2F...&param=valeur. Les jetons {token} du chemin
     * sont remplacés par les paramètres correspondants ; les autres
     * paramètres sont ajoutés à la query string.
     *
     * @param array<string,string|int> $parameters
     */
    private function ppdsUrl(string $path, array $parameters = []): string
    {
        $query = '';

        foreach ($parameters as $key => $value) {
            $token = '{' . $key . '}';

            if (str_contains($path, $token)) {
                $path = str_replace($token, rawurlencode((string) $value), $path);
            } else {
                $query .= '&' . rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
            }
        }

        return $this->frontControllerPrefix() . rawurlencode($path) . $query;
    }

    private function chooseForm(Tree $tree): string
    {
        $action = $this->choisirUrl($tree);

        return $this->summaryCss()
            . '<div class="ppds-sommaire">'
            . '<h3 style="margin-top:0;color:#c2185b;">🙂 Retrouvez votre fiche</h3>'
            . '<form method="post" action="' . e($action) . '" class="ppds-choisir row g-2 align-items-end">'
            . csrf_field()
            . '<div class="col-6 col-md-3">'
            . '<label class="form-label mb-1" for="ppds-ch-surn">Nom</label>'
            . '<input class="form-control form-control-sm" id="ppds-ch-surn" name="surn" required maxlength="60">'
            . '</div>'
            . '<div class="col-6 col-md-3">'
            . '<label class="form-label mb-1" for="ppds-ch-givn">Prénom</label>'
            . '<input class="form-control form-control-sm" id="ppds-ch-givn" name="givn" maxlength="60">'
            . '</div>'
            . '<div class="col-4 col-md-2">'
            . '<label class="form-label mb-1" for="ppds-ch-year">Année naiss.</label>'
            . '<input class="form-control form-control-sm" id="ppds-ch-year" name="year" inputmode="numeric" maxlength="4">'
            . '</div>'
            . '<div class="col-8 col-md-4">'
            . '<button type="submit" class="btn btn-sm btn-primary">Afficher ma fiche</button>'
            . '</div>'
            . '</form>'
            . '<p class="small mb-0 mt-2" style="color:#7a6a55;">'
            . '🔒 Confidentialité : seules les fiches publiques de l\'arbre sont accessibles. '
            . 'Les personnes privées (notamment les vivants dont le nom est masqué) '
            . 'n\'apparaissent ni dans la recherche, ni dans l\'éventail : elles y '
            . 'figurent comme « Privé » tant que l\'on n\'est pas connecté avec un compte autorisé.'
            . '</p>'
            . '<p class="small mt-1" style="text-align:center;">'
            . ($this->contactEmail() === '' ? '' : '<a href="' . e($this->contactMailto(
                'Demande de compte membre',
                "Bonjour,\n\nJe visite l'arbre familial et souhaiterais un compte membre pour accéder aux informations privées.\n\nNom :\nPrénom :\nLien avec la famille :\n\nMerci d'avance."
            )) . '" title="Demander un accès membre par e-mail">✉️ Demander un accès membre</a>')
            . '</p>'
            . '</div>';
    }

    /**
     * Traitement du formulaire : recherche puis mémorisation en cookie.
     */
    private function chooseSubmit(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        // Le jeton CSRF est déjà vérifié par le middleware natif CheckCsrf
        // (le formulaire contient csrf_field()) : aucune vérification ici.

        $surn = mb_strtoupper(trim(Validator::parsedBody($request)->string('surn', '')));
        $givn = trim(Validator::parsedBody($request)->string('givn', ''));
        $year = trim(Validator::parsedBody($request)->string('year', ''));

        $candidates = $this->searchIndividuals($tree, $surn, $givn, $year === '' ? null : (int) $year);

        // Un seul candidat : on mémorise et on revient à l'accueil.
        if (count($candidates) === 1) {
            return $this->rememberAndRedirect($tree, $candidates[0]['xref']);
        }

        // Zéro ou plusieurs : petite page de sélection.
        // Pas de route nommée « tree-page » ni de helper url() en webtrees 2.2 :
        // on utilise l'URL explicite du site (pattern validé sur ce site,
        // identique aux liens du nuage de noms et des listes).
        $home = $this->frontControllerPrefix() . '%2Ftree%2F' . rawurlencode($tree->name());
        $html = '<h2 class="wt-page-title">Choisissez votre fiche</h2>';

        if ($candidates === []) {
            $html .= '<div class="alert alert-warning">Aucune personne visible ne correspond'
                . ' à « ' . e($givn . ' ' . $surn) . ' »'
                . ($year !== '' ? ' née vers ' . e($year) : '') . '.</div>';
        } else {
            $html .= '<p>Plusieurs personnes correspondent. Laquelle est la vôtre ?</p><ul>';
            foreach ($candidates as $c) {
                $url = $this->ppdsUrl(self::ROUTE_CHOISIR_URL, [
                    'tree' => $tree->name(),
                    'xref' => $c['xref'],
                ]);
                $html .= '<li><a href="' . e($url) . '">' . $c['name'] . '</a>'
                    . ' <span class="text-muted">' . e($c['lifespan']) . '</span></li>';
            }
            $html .= '</ul>';
        }

        $html .= '<p><a class="btn btn-outline-secondary" href="' . e($home) . '">Retour à l’accueil</a></p>';

        return response(view('layouts/default', [
            'content' => $html,
            'request' => $request,
            'title'   => 'Choisir ma fiche',
            'tree'    => $tree,
        ]));
    }

    /**
     * Lien de confirmation (depuis la page de sélection) ou réinitialisation.
     */
    private function chooseReset(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $xref = Validator::queryParams($request)->isXref()->string('xref', '');

        if ($xref !== '') {
            return $this->rememberAndRedirect($tree, $xref);
        }

        return $this->rememberAndRedirect($tree, '');
    }

    /**
     * Recherche : patronyme exact (n_surn), prénom en préfixe (n_givn),
     * année de naissance à ± 2 ans. Ne retourne que les fiches visibles.
     *
     * @return list<array{xref:string,name:string,lifespan:string}>
     */
    private function searchIndividuals(Tree $tree, string $surn, string $givn, int|null $year): array
    {
        if ($surn === '') {
            return [];
        }

        $query = DB::table('name AS n')
            ->join('individuals AS i', static function ($join): void {
                $join->on('n.n_file', '=', 'i.i_file')->on('n.n_id', '=', 'i.i_id');
            })
            ->where('n.n_file', '=', $tree->id())
            ->where('n.n_surn', '=', $surn)
            ->limit(100)
            ->select(['i.i_id AS xref']);

        if ($givn !== '') {
            $query->where('n.n_givn', 'LIKE', $givn . '%');
        }

        if ($year !== null) {
            if ($year < 1 || $year > 9999) {
                return [];
            }

            // Fenêtre de ± 2 ans autour de l'année demandée (jours juliens).
            $jd_min = gregoriantojd(1, 1, max(1, $year - 2));
            $jd_max = gregoriantojd(12, 31, min(32767, $year + 2));

            $query->leftJoin('dates AS d', static function ($join): void {
                $join->on('d.d_file', '=', 'i.i_file')
                     ->on('d.d_gid', '=', 'i.i_id')
                     ->where('d.d_fact', '=', 'BIRT');
            })
            ->where('d.d_julianday1', '>=', $jd_min)
            ->where('d.d_julianday1', '<=', $jd_max);
        }

        $out  = [];
        $seen = [];

        foreach ($query->get() as $row) {
            $xref = (string) $row->xref;

            if (isset($seen[$xref])) {
                continue;
            }
            $seen[$xref] = true;

            $person = Registry::individualFactory()->make($xref, $tree);

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                continue;
            }

            $name = strip_tags((string) preg_replace('/></', '> <', $person->fullName()));
            $name = trim((string) preg_replace('/\s+/', ' ', html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

            $out[] = [
                'xref'     => $xref,
                'name'     => e($name),
                'lifespan' => strip_tags($person->lifespan()),
            ];
        }

        return $out;
    }

    /**
     * Mémorise (ou efface) le cookie du visiteur, puis retourne à l'accueil.
     */
    private function rememberAndRedirect(Tree $tree, string $xref): ResponseInterface
    {
        if ($xref !== '') {
            $resolved = $this->resolveIndividualXref($tree, $xref);
            $person = $resolved === null ? null : Registry::individualFactory()->make($resolved, $tree);

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                throw new HttpNotFoundException('Cette fiche est introuvable ou non visible.');
            }

            $xref = $person->xref();
        }

        // La réponse Nyholm de webtrees n'accepte pas ->headers->setCookie
        // (propriété privée) : on pose le cookie nativement avec setcookie().
        $path = $this->frontControllerPrefix() . '%2Ftree%2F' . rawurlencode($tree->name());

        $options = [
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ];

        if ($xref === '') {
            // Effacer : cookie expiré + session nettoyée + préférence du
            // compte supprimée (sinon, pour un membre connecté, la
            // préférence — prioritaire — restaure aussitôt son choix).
            if (isset($_SESSION)) {
                unset($_SESSION[self::COOKIE_NAME . '_' . $tree->id()]);
            }
            setcookie(self::COOKIE_NAME, '', ['expires' => 1] + $options);

            if (Auth::check()) {
                Auth::user()->setPreference(self::PREF_NAME . '_' . $tree->id(), '');
            }
        } else {
            // Session (fiable) + cookie (persistance entre visites).
            if (isset($_SESSION)) {
                $_SESSION[self::COOKIE_NAME . '_' . $tree->id()] = $xref;
            }

            // Membre connecté : le choix est rattaché au compte (tous appareils).
            if (Auth::check()) {
                Auth::user()->setPreference(self::PREF_NAME . '_' . $tree->id(), $xref);
            }

            setcookie(self::COOKIE_NAME, $xref, ['expires' => time() + self::COOKIE_DAYS * 86400] + $options);
        }

        return redirect($path);
    }

    /**
     * XREF choisi par CE visiteur : session d'abord, puis cookie.
     * Null si aucun choix (ou choix devenu invalide / non visible).
     */
    private function visitorXref(Tree $tree): string|null
    {
        // Membre connecté : la préférence du compte prime sur le cookie.
        if (Auth::check()) {
            $pref = Auth::user()->getPreference(self::PREF_NAME . '_' . $tree->id(), '');

            if ((string) $pref !== '') {
                $_SESSION[self::COOKIE_NAME . '_' . $tree->id()] = (string) $pref;
                $_COOKIE[self::COOKIE_NAME] = (string) $pref;
            }
        }

        $xref = $_SESSION[self::COOKIE_NAME . '_' . $tree->id()] ?? $_COOKIE[self::COOKIE_NAME] ?? '';

        $xref = $this->resolveIndividualXref($tree, (string) $xref);

        if ($xref === null) {
            return null;
        }

        $person = Registry::individualFactory()->make($xref, $tree);

        if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
            return null;
        }

        return $xref;
    }

    /**
     * Sommaire de l'individu choisi : photo, nom, dates, liens lignée.
     * Visiteur non connecté : noms des vivants masqués (règle du site).
     */
    private function visitorSummary(Tree $tree): string
    {
        $xref = $this->visitorXref($tree);

        if ($xref === null) {
            return $this->chooseForm($tree);
        }

        $person = Registry::individualFactory()->make($xref, $tree);

        if (!$person instanceof Individual) {
            return $this->chooseForm($tree);
        }

        $photo = '<div class="ppds-sommaire-photo">'
            . $person->displayImage(60, 75, 'crop', [])
            . '</div>';

        $name = $person->canShowName()
            ? '<a href="' . e($person->url()) . '">' . $person->fullName() . '</a>'
            : '<span title="' . e(self::CONFIDENTIAL_MESSAGE) . '">Confidentiel</span>';

        $born = $this->eventPhrase($person, ['BIRT', 'CHR', 'BAPM'], 'Né(e)');
        $died = $this->eventPhrase($person, ['DEAT', 'BURI'], 'Décédé(e)');
        $dates = implode(' — ', array_filter([$born, $died], static fn (string $l): bool => $l !== ''));

        $anc  = $this->lineageUrl($person, 'ancestors');
        $desc = $this->lineageUrl($person, 'descendants');

        $links = '';
        if (Auth::check()) {
            $links = '<div class="ppds-sommaire-liens">'
                . ($anc  !== null ? '<a class="btn btn-sm btn-outline-primary" href="' . e($anc) . '">Ses ancêtres</a> ' : '')
                . ($desc !== null ? '<a class="btn btn-sm btn-outline-primary" href="' . e($desc) . '">Ses descendants</a> ' : '')
                . '<a class="btn btn-sm btn-outline-secondary" href="' . e($person->url()) . '">Sa fiche</a>'
                . '</div>';
        }

        $change = $this->choisirUrl($tree);

        // Visiteur : invitation à se connecter pour rattacher le choix à un
        // compte (le choix survivra alors sur tous ses appareils).
        $login = '';
        if (!Auth::check()) {
            $login_url = route(LoginPage::class, [
                'tree' => $tree->name(),
                'url'  => $this->frontControllerPrefix() . '%2Ftree%2F' . rawurlencode($tree->name()),
            ]);

            $login = '<div class="small mt-1">'
                . '<a href="' . e($login_url) . '" title="Connectez-vous pour conserver votre fiche sur tous vos appareils">'
                . '💾 Se connecter pour conserver ce choix sur tous vos appareils</a></div>';
        }

        return $this->summaryCss()
            . '<div class="ppds-sommaire">'
            . '<h3 style="margin-top:0;color:#c2185b;">🙂 Votre fiche sur cet arbre</h3>'
            . '<div class="ppds-sommaire-corps">' . $photo
            . '<div><strong>' . $name . '</strong>'
            . ($dates !== '' ? '<div class="ppds-dates">' . $dates . '</div>' : '')
            . '</div></div>'
            . $links
            . $login
            . '<div class="small mt-2"><a href="' . e($change) . '">Ce n’est pas vous ? Choisissez une autre fiche</a></div>'
            . '</div>';
    }

    /**
     * Prénom (et nom) de l'individu choisi, pour personnaliser le titre
     * du bloc d'accueil : « Bienvenue PRÉNOM dans notre arbre familial ».
     * Vide si le visiteur n'a rien choisi ou si la fiche est masquée.
     */
    private function visitorFirstName(Tree $tree): string
    {
        $xref = $this->visitorXref($tree);

        if ($xref === null) {
            return '';
        }

        $person = Registry::individualFactory()->make($xref, $tree);

        if (!$person instanceof Individual || !$person->canShowName()) {
            return '';
        }

        return strip_tags($person->fullName());
    }

    /**
     * Style du sommaire visiteur.
     */
    private function summaryCss(): string
    {
        return '<style>'
            . '.ppds-sommaire{background:#faf6f0;border:1px solid #e8d9c3;border-radius:8px;padding:12px 16px;margin:14px 0;}'
            . '.ppds-sommaire-corps{display:flex;gap:12px;align-items:center;}'
            . '.ppds-sommaire-photo img{border-radius:8px;border:1px solid #e8d9c3;}'
            . '.ppds-sommaire-liens{margin-top:8px;display:flex;flex-wrap:wrap;gap:6px;}'
            . '</style>';
    }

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
            $coords = $this->sharedPlaceCoords($fact->gedcom(), $tree);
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

        return $this->coordsFromGedcom($record->gedcom());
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

        if (isset($cache[$tree->id()])) {
            return $cache[$tree->id()];
        }

        $index = [];

        try {
            $xrefs = DB::table('other')
                ->where('o_file', '=', $tree->id())
                ->where('o_type', '=', '_LOC')
                ->pluck('o_id');
        } catch (\Throwable) {
            return $cache[$tree->id()] = $index;
        }

        foreach ($xrefs as $xref) {
            $record = Registry::locationFactory()->make((string) $xref, $tree);

            if ($record === null) {
                continue;
            }

            $gedcom = $record->gedcom();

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

        return $cache[$tree->id()] = $index;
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

    /* ---------------------------------------------------------------------
     * LIENS DE LÉGENDE
     * ------------------------------------------------------------------ */

    /**
     * Adresse d'une page de lignée PPDS (ancêtres ou descendants).
     */
    private function lineageUrl(Individual $person, string $type): string|null
    {
        return $this->ppdsUrl(self::ROUTE_URL, [
            'tree' => $person->tree()->name(),
            'xref' => $person->xref(),
            'type' => $type,
        ]);
    }

    /**
     * @param class-string $module_class
     */
    private function nativeChartUrl(string $module_class, Individual $person): string|null
    {
        try {
            return app($module_class)->chartUrl($person);
        } catch (\Throwable) {
            return null;
        }
    }

    private function ancestorsUrl(Individual $person): string
    {
        return $this->lineageUrl($person, 'ancestors')
            ?? $this->nativeChartUrl(AncestorsChartModule::class, $person)
            ?? $person->url();
    }

    private function descendantsUrl(Individual $person): string
    {
        return $this->lineageUrl($person, 'descendants')
            ?? $this->nativeChartUrl(DescendantsChartModule::class, $person)
            ?? $person->url();
    }

    /* ---------------------------------------------------------------------
     * CONTENUS DE LA PAGE D'ACCUEIL
     * ------------------------------------------------------------------ */

    private const int CLOUD_LIMIT = 10;

    /**
     * Remplit les conteneurs du bloc HTML d'accueil (par leur identifiant).
     *
     * Chaque conteneur n'est rempli qu'une seule fois (attribut data-ppds).
     */
    /**
     * Jetons texte [[...]] du bloc accueil → conteneurs cibles
     * (miroir PHP de la table TOKENS du script d'injection).
     */
    private const array ACCUEIL_TOKEN_TARGETS = [
        'derniere-naissance' => 'ppds-phrase-naissance',
        'dernier-deces'      => 'ppds-phrase-deces',
        'date-naissance'     => 'cb-date-naissance',
        'date-deces'         => 'cb-date-deces',
        'courrier'           => 'cb-contact-courrier',
        'telephone'          => 'cb-tel',
        'bienvenue-nom'      => 'cb-bienvenue-nom',
    ];

    private function homeInjectionScript(Tree $tree, int $block_id, string $accueil_html): string
    {
        $builders = [
            'cb-stats'               => fn (): string => $this->statsLine($tree),
            'cb-plus-grande-famille' => fn (): string => $this->largestFamiliesLine($tree),
            'cb-nuage-noms'          => fn (): string => $this->surnamesCloud($tree),
            'branches'               => fn (): string => $this->branchesHtml($tree, $block_id),
            'cb-record-vivante-f'    => fn (): string => $this->livingRecord($tree, 'F'),
            'cb-record-vivante-m'    => fn (): string => $this->livingRecord($tree, 'M'),
            'cb-naissance-media'     => fn (): string => $this->birthMediaHtml($tree),
            'cb-date-naissance'      => fn (): string => $this->latestEventDate($tree, 'BIRT'),
            'cb-date-deces'          => fn (): string => $this->latestEventDate($tree, 'DEAT'),
            'ppds-phrase-naissance'  => fn (): string => $this->datePhrase($this->latestEventDate($tree, 'BIRT'), 'né(e)'),
            'ppds-phrase-deces'      => fn (): string => $this->datePhrase($this->latestEventDate($tree, 'DEAT'), 'décédé(e)'),
            'cb-contact-courrier'    => fn (): string => $this->contactMail($block_id),
            'cb-tel'                 => fn (): string => $this->contactPhone($block_id),
            'cb-choisir-individu'    => fn (): string => $this->visitorSummary($tree),
            'cb-bienvenue-nom'       => fn (): string => $this->visitorFirstName($tree),
        ];

        // v1.1.13 : seuls les conteneurs réellement présents dans le HTML du
        // bloc (id="..." direct ou jeton [[...]] du miroir ACCUEIL_TOKEN_TARGETS)
        // sont CALCULÉS. Avant, les 15 builders s'exécutaient à chaque rendu
        // de l'accueil (dont 4 BFS branchStats + 4 requêtes earliestAncestor),
        // même pour un bloc qui n'utilisait que quelques conteneurs.
        $requested = [];

        foreach (array_keys($builders) as $id) {
            if (str_contains($accueil_html, 'id="' . $id . '"')) {
                $requested[$id] = true;
            }
        }

        foreach (self::ACCUEIL_TOKEN_TARGETS as $token => $target) {
            if (str_contains($accueil_html, '[[' . $token . ']]')) {
                $requested[$target] = true;
            }
        }

        $builders = array_intersect_key($builders, $requested);

        if ($builders === []) {
            // Rien à injecter (le HTML personnalisé n'utilise aucun conteneur) :
            // seul le CSS des popups reste utile (jetons déjà remplacés côté serveur).
            return $this->contactCss();
        }

        $targets = [];

        foreach ($builders as $id => $builder) {
            try {
                $html = $builder();
            } catch (\Throwable) {
                $html = '';
            }

            // Cible vide : on la garde quand même (chaîne vide) pour que son jeton disparaisse.
            $targets[$id] = $html;
        }

        $json = (string) json_encode($targets, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $script = <<<'JS'
(function () {
  var TARGETS = __TARGETS__;

  // Jetons texte : [[date-naissance]], [[date-deces]], [[courrier]], [[telephone]].
  // Du texte simple survit toujours à l'éditeur de webtrees (contrairement aux <span>).
  var TOKENS = {
    'derniere-naissance': 'ppds-phrase-naissance',
    'dernier-deces': 'ppds-phrase-deces',
    'date-naissance': 'cb-date-naissance',
    'date-deces': 'cb-date-deces',
    'courrier': 'cb-contact-courrier',
    'telephone': 'cb-tel',
    'bienvenue-nom': 'cb-bienvenue-nom'
  };
  var TOKEN_RE = /\[\[([a-z-]+)\]\]/g;

  function replaceTokens() {
    var root = document.querySelector('.accueil');
    if (!root) { return; }
    var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null);
    var nodes = [];
    while (walker.nextNode()) {
      if (walker.currentNode.nodeValue.indexOf('[[') !== -1) { nodes.push(walker.currentNode); }
    }
    nodes.forEach(function (node) {
      var text = node.nodeValue;
      TOKEN_RE.lastIndex = 0;
      if (!TOKEN_RE.test(text)) { return; }
      TOKEN_RE.lastIndex = 0;
      var frag = document.createDocumentFragment();
      var last = 0, m, changed = false;
      while ((m = TOKEN_RE.exec(text)) !== null) {
        var target = TOKENS[m[1]];
        if (!target) { continue; }               // jeton inconnu : laissé tel quel
        changed = true;
        if (m.index > last) { frag.appendChild(document.createTextNode(text.slice(last, m.index))); }
        var html = TARGETS[target] || '';         // contenu vide : le jeton disparaît
        if (html) {
          var tpl = document.createElement('template');
          tpl.innerHTML = html;
          frag.appendChild(tpl.content);
        }
        last = m.index + m[0].length;
      }
      if (!changed) { return; }                   // rien à remplacer : on ne touche pas au DOM (évite une boucle)
      if (last < text.length) { frag.appendChild(document.createTextNode(text.slice(last))); }
      node.parentNode.replaceChild(frag, node);
    });
  }

  function inject() {
    Object.keys(TARGETS).forEach(function (id) {
      var el = document.getElementById(id);
      if (el && el.getAttribute('data-ppds') !== 'ok') {
        el.setAttribute('data-ppds', 'ok');
        el.innerHTML = TARGETS[id];
      }
    });
    replaceTokens();
  }

  function start() {
    inject();
    // Retour depuis une autre page via le cache du navigateur (bfcache) :
    // les scripts ne sont pas rejoués, on réinjecte les conteneurs à la main.
    window.addEventListener('pageshow', function (e) {
      if (e.persisted) { inject(); }
    });
    var observer = new MutationObserver(inject);
    observer.observe(document.body, { childList: true, subtree: true });
    setTimeout(function () { observer.disconnect(); }, 8000);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
JS;

        // Le JS « arbre interactif plein écran » n'est nécessaire que si le
        // conteneur des branches est calculé (liens onclick ppdsOpenTree).
        $prefix = isset($builders['branches']) ? $this->openTreeJs() : '';

        return $this->contactCss() . '<script>' . $prefix . str_replace('__TARGETS__', $json, $script) . '</script>';
    }

    /**
     * Date complète de la naissance (ou du décès) la plus récente visible
     * de l'arbre. Recherche dans la table des dates, sans lire tous les individus.
     */
    private function latestEventDate(Tree $tree, string $tag): string
    {
        // Confidentialité : pour un visiteur, webtrees masque les personnes
        // vivantes ; la dernière date « visible » ne serait pas la vraie dernière
        // et ne correspondrait pas au nom affiché. Aucune date n'est donc envoyée
        // aux visiteurs.
        if (!Auth::check()) {
            return '';
        }

        $candidates = DB::table('dates')
            ->where('d_file', '=', $tree->id())
            ->where('d_fact', '=', $tag)
            ->orderBy('d_julianday2', 'desc')
            ->limit(60)
            ->pluck('d_gid');

        $checked = [];

        foreach ($candidates as $xref) {
            $xref = (string) $xref;

            if (isset($checked[$xref])) {
                continue;
            }

            $checked[$xref] = true;
            $person         = Registry::individualFactory()->make($xref, $tree);

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                continue;
            }

            foreach ($person->facts([$tag]) as $fact) {
                if ($fact->canShow() && $fact->date()->isOK()) {
                    return $fact->date()->display();
                }
            }
        }

        return '';
    }

    /**
     * Carte « record vivant » : la personne la plus âgée encore vivante du sexe donné.
     *
     * Le nom, l'âge et le lien ne sont calculés ni envoyés qu'aux membres connectés ;
     * un visiteur ne reçoit que le titre et le message de confidentialité.
     * Contenu seul : la boîte (fond, liseré) est fournie par la cellule .rec-f / .rec-m.
     */
    private function livingRecord(Tree $tree, string $sex): string
    {
        $title = $sex === 'F' ? '👩 La doyenne vivante' : '👴 Record masculin vivant';

        $confidential = '<div class="rec-titre">' . $title . '</div>'
            . '<strong>Cette information est confidentielle et ne peut pas être affichée.</strong>';

        if (!Auth::check()) {
            return $confidential;
        }

        $today  = (new GregorianCalendar())->ymdToJd((int) date('Y'), (int) date('n'), (int) date('j'));
        $cutoff = (int) floor($today - self::MAX_LIVING_AGE * 365.25);

        // Naissances les plus anciennes d'abord, parmi les personnes nées depuis
        // moins de MAX_LIVING_AGE ans ; la première sans décès enregistré est la
        // plus âgée. Décès lu dans le GEDCOM brut (insensible à la vie privée).
        for ($offset = 0; $offset < 5000; $offset += 500) {
            $rows = DB::table('dates')
                ->join('individuals', static function ($join): void {
                    $join->on('d_gid', '=', 'i_id')->on('d_file', '=', 'i_file');
                })
                ->where('d_file', '=', $tree->id())
                ->where('d_fact', '=', 'BIRT')
                ->where('i_sex', '=', $sex)
                ->where('d_julianday1', '>=', $cutoff)
                ->where('d_julianday1', '>', 0)
                ->orderBy('d_julianday1')
                ->offset($offset)
                ->limit(500)
                ->select(['i_id AS xref', 'i_gedcom AS gedcom', 'd_julianday1 AS jd'])
                ->get();

            if ($rows->isEmpty()) {
                return '';
            }

            foreach ($rows as $row) {
                if (str_contains("\n" . $row->gedcom, "\n1 DEAT")) {
                    continue;
                }

                $person = Registry::individualFactory()->make((string) $row->xref, $tree, (string) $row->gedcom);

                if (!$person instanceof Individual || !$person->canShowName()) {
                    return $confidential;
                }

                $age = (int) floor(($today - (int) $row->jd) / 365.25);

                return '<div class="rec-age">' . $age . ' ans</div>'
                    . '<div class="rec-titre">' . $title . '</div>'
                    . '<strong><a href="' . e($person->url()) . '">' . $person->fullName() . '</a></strong>';
            }
        }

        return '';
    }

    /**
     * Média (acte, photo) rattaché à la naissance la plus ancienne visible de l'arbre.
     */
    private function birthMediaHtml(Tree $tree): string
    {
        $candidates = DB::table('dates')
            ->where('d_file', '=', $tree->id())
            ->where('d_fact', '=', 'BIRT')
            ->where('d_julianday1', '>', 0)
            ->orderBy('d_julianday1')
            ->limit(60)
            ->pluck('d_gid');

        $checked = [];

        foreach ($candidates as $xref) {
            $xref = (string) $xref;

            if (isset($checked[$xref])) {
                continue;
            }

            $checked[$xref] = true;
            $person         = Registry::individualFactory()->make($xref, $tree);

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                continue;
            }

            // La naissance la plus ancienne visible : on s'arrête sur elle.
            foreach ($person->facts(['BIRT']) as $fact) {
                if (!$fact->canShow()) {
                    continue;
                }

                preg_match_all('/(?:^|\n)2 OBJE @([^@\n]+)@/', "\n" . $fact->gedcom(), $matches);

                foreach ($matches[1] ?? [] as $media_xref) {
                    $media = Registry::mediaFactory()->make($media_xref, $tree);

                    if (!$media instanceof Media || !$media->canShow()) {
                        continue;
                    }

                    $file = method_exists($media, 'firstImageFile') ? $media->firstImageFile() : null;

                    if ($file === null) {
                        foreach ($media->mediaFiles() as $candidate) {
                            if (!method_exists($candidate, 'isImage') || $candidate->isImage()) {
                                $file = $candidate;
                                break;
                            }
                        }
                    }

                    if ($file === null) {
                        continue;
                    }

                    $title = trim((string) preg_replace('/\s+/', ' ', strip_tags($media->fullName())));

                    return '<a href="' . e($media->url()) . '" target="_blank" rel="noopener"'
                        . ' title="Voir le média sur la fiche de ' . e(strip_tags($person->fullName())) . '">'
                        . '<img src="' . e($file->imageUrl(520, 400, 'contain')) . '" alt="' . e($title) . '" loading="lazy"'
                        . ' style="max-width:100%; height:auto; max-height:420px; margin-top:16px; border-radius:10px;'
                        . ' border:1px solid #f8bbd0; box-shadow:0 2px 10px rgba(0,0,0,0.10); background:#fff;"></a>'
                        . '<div style="font-size:0.85em; color:#8a7a68; margin-top:6px;">📄 ' . e($title) . '</div>';
                }
            }

            return '';
        }

        return '';
    }

    /* ---- Origine des branches ---- */

    /**
     * Ouvre l'arbre interactif dans un nouvel onglet, en « plein écran CSS ».
     */
    private function openTreeJs(): string
    {
        return <<<'JS'
window.ppdsOpenTree = function (url) {
  var w = window.open(url, '_blank');
  if (!w) { return true; }
  var tries = 0;
  function fullscreen() {
    tries++;
    try {
      var doc = w.document;
      var tree = doc.querySelector('.wt-chart-interactive, #tv_out');
      if (tree) {
        var st = doc.createElement('style');
        st.id = 'ppds-fullscreen-css';
        st.textContent =
          'body{overflow:hidden!important;margin:0!important;}' +
          '.navbar,.nav,.navbar-collapse,header,footer,.wt-footer,.breadcrumbs,.wt-breadcrumbs{display:none!important;}' +
          '.wt-chart-interactive,#tv_out{position:fixed!important;top:0!important;left:0!important;width:100vw!important;height:100vh!important;z-index:2147483000!important;background:#fff!important;margin:0!important;padding:0!important;overflow:auto!important;}';
        doc.head.appendChild(st);
        return;
      }
    } catch (e) {}
    if (tries < 60) { setTimeout(fullscreen, 500); }
  }
  fullscreen();
  return false;
};

JS;
    }

    /**
     * « 🌿 Nos branches » : pour chaque branche configurée, lien vers l'arbre
     * interactif, statistiques au survol du nom, remerciements au survol, et
     * lieu d'origine du plus ancien ancêtre portant chaque patronyme (♂ et ♀).
     */
    private function branchesHtml(Tree $tree, int $block_id): string
    {
        $branches = $this->sosaBranches($tree);

        if ($branches === []) {
            return '';
        }

        $thanks = $this->parseThanks($this->getBlockSetting($block_id, 'thanks', ''));

        foreach ($branches as $key => $branch) {
            $branches[$key]['note'] = $thanks[$branch['sosa']] ?? '';
        }

        $html = '<div style="background:#faf6f0; border:1px solid #e8d9c3; border-radius:8px; padding:15px 20px; margin:20px 0;">'
            . '<h3 style="margin-top:0; color:#c2185b;">🌿 Nos branches</h3>';

        foreach ($branches as $branch) {
            $male   = $this->earliestAncestor($tree, $branch['surn_m'], 'M', false);
            $female = $this->earliestAncestor($tree, $branch['surn_f'], 'F', false);

            $fallback_male   = $this->earliestAncestor($tree, $branch['surn_m'], 'M', true);
            $fallback_female = $this->earliestAncestor($tree, $branch['surn_f'], 'F', true);

            $xref = $branch['xref'];

            // Popup de statistiques au survol du nom de la branche (v0.7.0).
            $founder = $xref !== '' ? Registry::individualFactory()->make($xref, $tree) : null;
            $stats   = $founder instanceof Individual ? $this->branchStats($founder) : null;

            $stats_popup = $stats === null ? '' : '<span class="ppds-popup">'
                . I18N::number($stats['generations']) . ' génération(s), '
                . I18N::number($stats['individuals']) . ' individu(s), '
                . I18N::number($stats['families']) . ' famille(s)</span>';

            if ($xref !== '') {
                $url = route('module', ['module' => 'tree', 'action' => 'Chart', 'tree' => $tree->name(), 'xref' => $xref]);

                $link = '<a class="ppds-lien" href="' . e($url) . '" target="_blank" onclick="return window.ppdsOpenTree(this.href);"'
                    . ' style="color:#1a5fb4;" title="Ouvrir l’arbre interactif de la branche en plein écran (nouvel onglet)">'
                    . '<strong>La Branche ' . e($branch['label']) . '</strong></a>';
            } else {
                $link = '<strong>La Branche ' . e($branch['label']) . '</strong>';
            }

            if ($stats_popup !== '') {
                $link = '<span class="ppds-merci ppds-stats" tabindex="0">' . $link . $stats_popup . '</span>';
            }

            $html .= '<p style="margin-bottom:14px;">• ' . $link;

            if ($branch['note'] !== '') {
                $html .= ' — <span class="ppds-merci ppds-thanks" tabindex="0">🙏 Remerciements'
                    . '<span class="ppds-popup">' . str_replace(["\r\n", "\r", "\n"], '<br>', e($branch['note'])) . '</span></span>';
            }

            $html .= '<br>&#x2642; Originaire de ' . $this->originText($male, $fallback_male)
                . '<br>&#x2640; Originaire de ' . $this->originText($female, $fallback_female)
                . '</p>';
        }

        return $html . '</div>';
    }

    /**
     * Statistiques d'une branche, calculées depuis l'ancêtre souche :
     * générations (la souche = génération 1), individus et familles.
     *
     * Comptage complet, SANS filtre de confidentialité : les chiffres sont
     * identiques pour tous (choix utilisateur v0.7.0).
     *
     * @return array{generations:int, individuals:int, families:int}
     */
    private function branchStats(Individual $founder): array
    {
        $generations = 1;
        $individuals = 1;
        $families    = [];

        $level = [$founder];
        $seen  = [$founder->xref() => true];

        while ($level !== [] && $generations < 40 && $individuals < self::MAX_PEOPLE_PER_SERIES) {
            $next = [];

            foreach ($level as $person) {
                foreach ($person->spouseFamilies() as $family) {
                    $families[$family->xref()] = true;

                    foreach ($family->children() as $child) {
                        if (!$child instanceof Individual || isset($seen[$child->xref()])) {
                            continue;
                        }

                        $seen[$child->xref()] = true;
                        $next[]               = $child;
                        $individuals++;
                    }
                }
            }

            if ($next === []) {
                break;
            }

            $generations++;
            $level = $next;
        }

        return [
            'generations' => $generations,
            'individuals' => $individuals,
            'families'    => count($families),
        ];
    }

    /**
     * Les branches principales : un couple d'ancêtres par branche
     * (Sosa 8-9, 10-11, 12-13, 14-15), avec leurs patronymes et l'ancêtre
     * souche (lignée paternelle) qui sert de racine à l'arbre interactif.
     *
     * @return list<array{sosa:int,label:string,surn_m:string,surn_f:string,xref:string,note:string}>
     */
    private function sosaBranches(Tree $tree): array
    {
        $root = $this->resolveRoot($tree)['person'];

        if ($root === null) {
            return [];
        }

        $people   = $this->sosaAncestors($root, 4)['people'];
        $branches = [];

        for ($number = 8; $number <= 14; $number += 2) {
            $father = $people[$number] ?? null;
            $mother = $people[$number + 1] ?? null;

            if ($father === null && $mother === null) {
                continue;
            }

            $surn_m = $father !== null && $father->canShowName() ? $this->surnameOf($father) : '';
            $surn_f = $mother !== null && $mother->canShowName() ? $this->surnameOf($mother) : '';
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
                'xref'   => $this->paternalFounder($anchor)->xref(),
                'note'   => '',
            ];
        }

        return $branches;
    }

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
     * Le plus ancien individu visible portant ce patronyme et ce sexe,
     * éventuellement parmi ceux dont le lieu de naissance est renseigné.
     */
    private function earliestAncestor(Tree $tree, string $surname, string $sex, bool $with_place): ?Individual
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

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName() || !$person->getBirthDate()->isOK()) {
                continue;
            }

            if ($with_place && $person->getBirthPlace()->fullName() === '') {
                continue;
            }

            return $person;
        }

        return null;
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

    /* ---- Contact (réservé aux membres connectés) ---- */

    private function contactCss(): string
    {
        // Popup centré sous le texte,
        // sur une ligne ; sur petit écran, retour à la ligne autorisé.
        return '<style>'
            . '.ppds-merci{position:relative;cursor:help;border-bottom:1px dotted #c2185b;}'
            . '.ppds-merci .ppds-popup{display:none;position:absolute;z-index:9999;left:50%;transform:translateX(-50%);top:130%;'
            . 'width:max-content;white-space:nowrap;background:#fff;'
            . 'border:1px solid #e8d9c3;border-radius:8px;box-shadow:0 4px 12px rgba(0,0,0,.15);'
            . 'padding:14px 18px;text-align:center;font-size:1em;font-style:normal;line-height:1.7;color:#5d4a3a;}'
            . '.ppds-merci:hover .ppds-popup,.ppds-merci:focus .ppds-popup{display:block;}'
            . '@media (max-width:768px){.ppds-merci .ppds-popup{white-space:normal;width:max-content;max-width:80vw;}}'
            . '.ppds-thanks .ppds-popup{left:0;transform:none;white-space:normal;max-width:850px;text-align:left;font-size:1.05em;}'
            . '.ppds-stats{border-bottom:none;}'
            . '.ppds-stats .ppds-popup{left:50%;transform:translateX(-50%);white-space:nowrap;text-align:center;font-size:.95em;}'
            . '.ppds-lien{text-decoration:underline;}'
            . '</style>';
    }

    private function contactMail(int $block_id): string
    {
        $name    = $this->getBlockSetting($block_id, 'contact_name', '');
        $address = $this->getBlockSetting($block_id, 'contact_address', '');

        if (!Auth::check()) {
            return '<span class="ppds-merci" tabindex="0">par courrier<span class="ppds-popup">'
                . e(self::CONFIDENTIAL_MESSAGE) . '</span></span>';
        }

        if ($address === '' && $name === '') {
            return '';
        }

        $lines = array_filter([
            $name !== '' ? '<strong>' . e($name) . '</strong>' : '',
            nl2br(e($address), false),
        ], static fn (string $l): bool => $l !== '');

        return '<span class="ppds-merci" tabindex="0">par courrier<span class="ppds-popup">'
            . implode('<br>', $lines) . '</span></span>';
    }

    private function contactPhone(int $block_id): string
    {
        $name  = $this->getBlockSetting($block_id, 'contact_name', '');
        $phone = $this->getBlockSetting($block_id, 'contact_phone', '');

        if (!Auth::check()) {
            return '<span class="ppds-merci" tabindex="0">par téléphone<span class="ppds-popup">'
                . e(self::CONFIDENTIAL_MESSAGE) . '</span></span>';
        }

        if ($phone === '') {
            return '';
        }

        $number = (string) preg_replace('/[^\d+]/', '', $phone);
        $lines  = array_filter([
            '<a href="tel:' . e($number) . '">' . e($phone) . '</a>',
        ], static fn (string $l): bool => $l !== '');

        return '<span class="ppds-merci" tabindex="0">par téléphone<span class="ppds-popup">'
            . implode('<br>', $lines) . '</span></span>';
    }
	
    /* ---- Éventail des ancêtres (module webtrees-fan-chart) ---- */

    private function fanChartScript(Tree $tree): string
    {
        // L'éventail suit le choix du visiteur s'il a sélectionné sa fiche,
        // sinon l'individu racine de l'arbre (comportement historique).
        $root = $this->resolveRoot($tree)['person'];

        $xref_visiteur = $this->visitorXref($tree);

        if ($xref_visiteur !== null) {
            $choisi = Registry::individualFactory()->make($xref_visiteur, $tree);

            if ($choisi instanceof Individual && $choisi->canShow()) {
                $root = $choisi;
            }
        }

        if ($root === null) {
            return '';
        }

        try {
            $module = Registry::container()->get(ModuleService::class)->findByName('_webtrees-fan-chart_');

            if ($module === null || !method_exists($module, 'chartUrl')) {
                return '';
            }

            $url = $module->chartUrl($root);

            // L'éventail est affiché en entier pour tous : on force le nombre
            // de générations dans l'URL. Si chartUrl contient déjà un
            // paramètre « generations » (réglage du module éventail), on le
            // REMPLACE (un doublon serait ignoré au profit du premier).
            if (preg_match('/([?&])generations=\d+/', $url)) {
                $url = preg_replace('/([?&])generations=\d+/', '${1}generations=' . self::GENERATIONS, $url);
            } else {
                $url .= (str_contains($url, '?') ? '&' : '?') . 'generations=' . self::GENERATIONS;
            }
        } catch (\Throwable) {
            return '';
        }

        $json     = (string) json_encode($url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $can_json = Auth::check() ? 'true' : 'false';

        $script = <<<'JS'
(function () {
  var URL_FAN = __URL__;
  var CAN_PRINT = __CAN_PRINT__;

  function purge(frame) {
    try {
      var doc = frame.contentDocument || frame.contentWindow.document;
      if (doc.getElementById('ppds-fan-css')) { return; }
      if (!doc.querySelector('svg,.wt-fan-chart,.fan-chart')) { setTimeout(function () { purge(frame); }, 500); return; }
      var st = doc.createElement('style');
      st.id = 'ppds-fan-css';
      st.textContent =
        'header,nav,footer,.wt-footer-container,.wt-breadcrumbs,.navbar,form,.wt-page-title,.btn,.btn-group,.form-select,.wt-chart-options,.wt-fan-chart-controls{display:none!important;}' +
        'body{margin:0!important;padding:0!important;overflow:auto!important;background:transparent!important;}' +
        '.container,.wt-main-container,.wt-main-content{max-width:100%!important;padding:0!important;margin:0!important;}' +
        '.wt-fan-chart,.fan-chart{width:100%!important;height:auto!important;margin:0 auto!important;}' +
        'svg{width:100%!important;height:auto!important;display:block;margin:0 auto!important;}' +
        '#inner-content,.wt-main-content{text-align:center!important;}';
      doc.head.appendChild(st);
    } catch (e) { setTimeout(function () { purge(frame); }, 500); }
  }

  function inject() {
    if (document.getElementById('ppds-fan-wrap')) { return; }

    // Tout en bas de la page, hors de la boîte du bloc, juste avant le pied de page.
    var host = document.getElementById('content') || document.querySelector('main');
    if (!host) { return; }

    // Pleine largeur de la fenêtre, sans la barre de défilement (évite le débordement horizontal).
    var box = document.createElement('div');
    box.id = 'ppds-fan-wrap';
    box.style.cssText = 'position:relative;left:50%;transform:translateX(-50%);clear:both;margin-top:2rem;background:transparent;border:0;padding:0;box-sizing:border-box;max-width:100vw;';
    function fit() { box.style.width = document.documentElement.clientWidth + 'px'; }
    fit();
    window.addEventListener('resize', fit);

    var frame = document.createElement('iframe');
    frame.src = URL_FAN;
    frame.title = '\u00c9ventail des anc\u00eatres';
    frame.style.cssText = 'width:100%;max-width:100%;height:1300px;border:0;display:block;margin:0 auto;background:transparent;';
    frame.addEventListener('load', function () { purge(frame); });

    box.appendChild(frame);

    if (CAN_PRINT) {
      // Bouton sous l'éventail : extrait le SVG/PNG du graphique (même origine)
      // et l'imprime seul dans une nouvelle fenêtre, en paysage.
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'btn btn-sm btn-outline-secondary ppds-fan-print ppds-noprint';
      btn.style.cssText = 'display:block;margin:10px auto 0;';
      btn.textContent = '\ud83d\udda8\ufe0f Imprimer l\u2019\u00e9ventail (paysage)';
      btn.addEventListener('click', function () {
        var doc = frame.contentDocument;
        var win = frame.contentWindow;

        // La fenêtre d'impression est ouverte IMMÉDIATEMENT (geste utilisateur,
        // donc anti-popup OK), puis remplie quand l'image est prête.
        var w = window.open('', '_blank');
        if (!w) { window.open(URL_FAN, '_blank', 'noopener'); return; }

        function fallback() {
          try { w.close(); } catch (e) {}
          window.open(URL_FAN, '_blank', 'noopener');
        }

        try {
          if (!doc || !win) { fallback(); return; }

          // 1) Intercepter l'image que l'export natif du module va produire.
          var captured = { url: null, type: '' };
          var origCreate = win.URL.createObjectURL.bind(win.URL);
          win.URL.createObjectURL = function (blob) {
            var u = origCreate(blob);
            if (u && blob && /png|jpeg|image|svg/.test(blob.type || '')) {
              captured.url = u;
              captured.type = blob.type || '';
            }
            return u;
          };
          try {
            var origAnchorClick = win.HTMLAnchorElement.prototype.click;
            win.HTMLAnchorElement.prototype.click = function () {
              var h = this.getAttribute('href') || '';
              if (/^(blob:|data:image)/.test(h)) {
                captured.url = h;
                captured.type = h.slice(0, 40);
                // L'image est capturée pour l'impression : pas de téléchargement.
                return undefined;
              }
              return origAnchorClick.apply(this, arguments);
            };
          } catch (e) {}
          try {
            // Interception de l'affectation directe « a.href = ... ».
            var hrefDesc = Object.getOwnPropertyDescriptor(win.HTMLAnchorElement.prototype, 'href');
            if (hrefDesc && hrefDesc.set) {
              Object.defineProperty(win.HTMLAnchorElement.prototype, 'href', {
                set: function (v) {
                  if (/^(blob:|data:image)/.test(v || '')) {
                    captured.url = v;
                    captured.type = (v || '').slice(0, 40);
                  }
                  return hrefDesc.set.call(this, v);
                },
                get: function () { return hrefDesc.get.call(this); }
              });
            }
          } catch (e) {}
          try {
            // Interception de setAttribute('href', ...) sur les liens.
            var origSetAttr = win.Element.prototype.setAttribute;
            win.Element.prototype.setAttribute = function (name, value) {
              try {
                var tag = (this.tagName || '').toLowerCase();
                if (tag === 'a' && (name || '').toLowerCase() === 'href' && /^(blob:|data:image)/.test(value || '')) {
                  captured.url = value;
                  captured.type = (value || '').slice(0, 40);
                }
              } catch (e2) {}
              return origSetAttr.apply(this, arguments);
            };
          } catch (e) {}

          // 2) Déclencher l'export PNG natif.
          var clicked = 0;
          var exportBtn = doc.getElementById('exportPNG') || doc.getElementById('exportSVG');
          if (exportBtn) {
            exportBtn.click();
            clicked++;
          }

          // 3) Imprimer automatiquement l'image produite.
          setTimeout(function () {
            win.URL.createObjectURL = origCreate;

            if (!captured.url) { fallback(); return; }

            var banner = '<img src="' + window.location.origin + '/header.png"'
              + ' style="display:block;margin:0 auto 3mm;max-width:100%;max-height:12vh;"'
              + ' onerror="this.remove()">';

            var d = w.document;
            d.open();
            d.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + document.title + '</title>'
              + '<style>'
              + '@page{size:A4 landscape;margin:3mm;}'
              + 'html,body{margin:0;padding:0;background:#fff;}'
              + 'img{display:block;margin:0 auto;max-width:100%;}'
              + '#ppds-img{width:100%;height:auto;max-height:none;}'
              + '</style></head><body>'
              + banner
              + '<img id="ppds-img" src="' + captured.url + '" alt="">'
              + '</body></html>');
            d.close();

            var printed = false;
            function doPrint() {
              if (printed) { return; }
              printed = true;
              try { w.focus(); w.print(); } catch (e) {}
            }

            var probe = new Image();
            probe.onload = function () {
              var finalUrl = captured.url;

              try {
                var c = document.createElement('canvas');
                c.width = probe.naturalWidth;
                c.height = probe.naturalHeight;

                var ctx = c.getContext('2d');
                ctx.drawImage(probe, 0, 0);

                var data = ctx.getImageData(0, 0, c.width, c.height).data;
                var W = c.width, H = c.height;
                var minX = W, minY = H, maxX = -1, maxY = -1;

                for (var y = 0; y < H; y++) {
                  for (var x = 0; x < W; x++) {
                    var i = (y * W + x) * 4;
                    if (data[i + 3] > 10 && !(data[i] > 248 && data[i + 1] > 248 && data[i + 2] > 248)) {
                      if (x < minX) { minX = x; }
                      if (x > maxX) { maxX = x; }
                      if (y < minY) { minY = y; }
                      if (y > maxY) { maxY = y; }
                    }
                  }
                }

                if (maxX > minX && maxY > minY) {
                  var pad = 10;
                  var sx  = Math.max(0, minX - pad);
                  var sy  = Math.max(0, minY - pad);
                  var cw  = Math.min(W - sx, maxX - minX + pad * 2);
                  var ch  = Math.min(H - sy, maxY - minY + pad * 2);

                  var c2 = document.createElement('canvas');
                  c2.width = cw;
                  c2.height = ch;
                  c2.getContext('2d').drawImage(probe, sx, sy, cw, ch, 0, 0, cw, ch);
                  finalUrl = c2.toDataURL('image/png');
                }
              } catch (et) {
              }

              var img = d.getElementById('ppds-img');
              if (img) {
                img.onload = function () { setTimeout(doPrint, 250); };
                img.onerror = fallback;
                img.src = finalUrl;
              } else {
                fallback();
              }
            };
            probe.onerror = fallback;
            probe.src = captured.url;

            setTimeout(doPrint, 8000);
          }, 1500);
        } catch (e) {
          fallback();
        }
      });
      box.appendChild(btn);
    }

    host.appendChild(box);
    purge(frame);
  }

  function start() {
    inject();
    var observer = new MutationObserver(inject);
    observer.observe(document.body, { childList: true, subtree: true });
    setTimeout(function () { observer.disconnect(); }, 8000);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
JS;

        return '<script>' . str_replace(['__URL__', '__CAN_PRINT__'], [$json, $can_json], $script) . '</script>';
    }
	
    /**
     * « Aujourd'hui, c'est X génération(s) sur notre arbre qui compte
     * N personne(s) réparties en M famille(s). » — générations calculées
     * sous la racine de l'arbre ; les nombres ouvrent les listes natives
     * complètes ; pluriels gérés.
     */
    private function statsLine(Tree $tree): string
    {
        $individuals = (int) DB::table('individuals')->where('i_file', '=', $tree->id())->count();
        $families    = (int) DB::table('families')->where('f_file', '=', $tree->id())->count();

        if ($individuals < 1) {
            return '';
        }

        $root        = $this->resolveRoot($tree)['person'];
        $generations = $root !== null ? $this->branchStats($root)['generations'] : 0;

        $individuals_url = route(IndividualListModule::class, ['tree' => $tree->name(), 'show_all' => 'yes', 'show_marnm' => '']);
        $families_url    = route(FamilyListModule::class, ['tree' => $tree->name(), 'show_all' => 'yes', 'show_marnm' => '']);

        return 'Aujourd’hui, c’est '
            . I18N::plural('%s génération', '%s générations', $generations)
            . ' sur notre arbre qui compte '
            . '<a href="' . e($individuals_url) . '" title="Voir la liste des personnes (à ce jour)" style="color:#1a5fb4; text-decoration:underline;">'
            . '<strong>' . I18N::plural('%s personne', '%s personnes', $individuals) . '</strong></a>'
            . ' réparties en '
            . '<a href="' . e($families_url) . '" title="Voir la liste des familles (à ce jour)" style="color:#1a5fb4; text-decoration:underline;">'
            . '<strong>' . I18N::plural('%s famille', '%s familles', $families) . '</strong></a>.';
    }

    /**
     * « La plus grande ramification » : toutes les familles ex æquo au nombre
     * maximal d'enfants. Les familles en double (même couple) ne comptent
     * qu'une fois.
     */
    private function largestFamiliesLine(Tree $tree): string
    {
        $rows = DB::table('link')
            ->where('l_type', '=', 'CHIL')
            ->where('l_file', '=', $tree->id())
            ->select(['l_from AS fam'])
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row->fam] = ($counts[(string) $row->fam] ?? 0) + 1;
        }

        if ($counts === []) {
            return '';
        }

        $max = max($counts);

        if ($max < 1) {
            return '';
        }

        $lines = [];
        $seen  = [];

        foreach (array_keys(array_filter($counts, static fn (int $n): bool => $n === $max)) as $xref) {
            $family = Registry::familyFactory()->make((string) $xref, $tree);

            if (!$family instanceof Family || !$family->canShow()) {
                continue;
            }

            $husband = $family->husband();
            $wife    = $family->wife();
            $couple  = ($husband instanceof Individual || $wife instanceof Individual)
                ? ($husband?->xref() ?? '') . '|' . ($wife?->xref() ?? '')
                : $family->xref();

            if (isset($seen[$couple])) {
                continue;
            }

            $seen[$couple] = true;

            $name = strip_tags((string) preg_replace('/></', '> <', $family->fullName()));
            $name = str_replace('++', '', $name);
            $name = trim((string) preg_replace('/\s+/', ' ', html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

            $lines[] = '&bull; <a href="' . e($family->url()) . '" style="color:inherit; text-decoration:underline;"><strong>' . e($name) . '</strong></a>';
        }

        if ($lines === []) {
            return '';
        }

        $intro = count($lines) === 1
            ? 'Bravo à la famille :'
            : 'Bravo aux ' . I18N::number(count($lines)) . ' familles :';

        return '🌿 <strong>La plus grande ramification : ' . I18N::number($max) . ' enfants !</strong><br>'
            . $intro . '<br>' . implode('<br>', $lines) . '.';
    }

    /**
     * Nuage des patronymes les plus représentés (taille = nombre de personnes).
     *
     * Les patronymes des huit ancêtres de référence (Sosa 8 à 15) sont toujours
     * présents, dans la couleur de leur branche sur la carte de dispersion.
     */
    private function surnamesCloud(Tree $tree): string
    {
        $rows = DB::table('name')
            ->where('n_file', '=', $tree->id())
            ->whereNotIn('n_surn', ['', '@N.N.'])
            ->distinct()
            ->select(['n_surn AS surn', 'n_id AS xref'])
            ->get();

        if ($rows->isEmpty()) {
            return '';
        }

        $people = [];

        foreach ($rows as $row) {
            $person = Registry::individualFactory()->make((string) $row->xref, $tree);

            if (!$person instanceof Individual || !$person->canShow() || !$person->canShowName()) {
                continue;
            }

            $surname = trim((string) $row->surn);

            if ($surname !== '') {
                $people[$surname][(string) $row->xref] = true;
            }
        }

        $totals = [];

        foreach ($people as $surname => $xrefs) {
            $totals[(string) $surname] = count($xrefs);
        }

        arsort($totals);

        $shown = array_slice($totals, 0, self::CLOUD_LIMIT, true);

        // Patronymes imposés : les huit ancêtres de référence.
        $forced = [];
        $root   = $this->resolveRoot($tree)['person'];

        if ($root !== null) {
            $ancestors = $this->sosaAncestors($root, 4)['people'];

            for ($number = 8; $number <= 15; $number++) {
                if (!isset($ancestors[$number]) || !$ancestors[$number]->canShowName()) {
                    continue;
                }

                $names   = $ancestors[$number]->getAllNames();
                $primary = $ancestors[$number]->getPrimaryName();
                $surname = (string) ($names[$primary]['surn'] ?? '');

                if ($surname !== '' && $surname !== '@N.N.') {
                    $forced[$this->plainSurname($surname)] ??= $this->sosaColor($number);
                }
            }
        }

        foreach ($totals as $surname => $total) {
            if (isset($forced[$this->plainSurname((string) $surname)]) && !isset($shown[$surname])) {
                $shown[$surname] = $total;
            }
        }

        arsort($shown);

        $max = max($shown);

        if ($max < 1) {
            return '';
        }

        $palette = ['#c2185b', '#d81b60', '#ad1457', '#e91e63', '#880e4f', '#6d4c41'];
        $html    = '';
        $index   = 0;

        foreach ($shown as $surname => $total) {
            $surname = (string) $surname;
            $plain   = $this->plainSurname($surname);

            if (isset($forced[$plain])) {
                $color = $forced[$plain];
            } else {
                $color = $palette[$index % count($palette)];
                $index++;
            }

            $size = 0.9 + (1.4 * $total / $max);

            $url = route(IndividualListModule::class, [
                'tree'       => $tree->name(),
                'surname'    => $surname,
                'show'       => 'indi',
                'alpha'      => mb_substr($surname, 0, 1),
                'show_marnm' => '',
            ]);

            $html .= '<a href="' . e($url) . '" style="display:inline-block; margin:4px 10px; font-size:' . round($size, 2) . 'em;'
                . ' font-weight:bold; color:' . $color . '; text-decoration:none;"'
                . ' title="' . $total . ' personnes portant ce nom — cliquer pour voir la liste">'
                . e($surname)
                . '<span style="font-size:0.55em; font-weight:normal; color:#8a7a68; vertical-align:super;"> ' . $total . '</span></a>';
        }

        return '<div class="accueil-legende">Les noms de famille&nbsp;des branches principales et&nbsp;les plus représentés :</div>'
            . $html;
    }

    /**
     * Patronyme en majuscules sans accents, pour comparer « ÉMILE » et « EMILE ».
     */
    private function plainSurname(string $surname): string
    {
        return strtr(
            mb_strtoupper($surname),
            ['À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
             'Î' => 'I', 'Ï' => 'I', 'Ô' => 'O', 'Ö' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
             'Ç' => 'C', 'Œ' => 'OE']
        );
    }

    /* ---------------------------------------------------------------------
     * MARQUAGE SOSA DE LA PAGE D'ACCUEIL
     * ------------------------------------------------------------------ */

    /**
     * Couleur d'étoile par numéro Sosa (Sosa 4, 6, 8, 10, 12 et 14 non marqués).
     */
    private const array SOSA_STAR_COLORS = [
        2  => '#e65100', 3  => '#e65100',
        5  => '#2e7d32', 7  => '#2e7d32',
        9  => '#6a1b9a', 11 => '#6a1b9a', 13 => '#6a1b9a', 15 => '#6a1b9a',
    ];

    /**
     * Les ancêtres Sosa 2 à 15 de la racine, repérés par leur nom dans le
     * bloc d'accueil (.accueil), sont précédés d'une étoile colorée.
     *
     * Racine = individu par défaut de l'arbre (comme la carte et les lignées).
     */
    private function sosaMarkerScript(Tree $tree): string
    {
        $root = $this->resolveRoot($tree)['person'];

        if ($root === null) {
            return '';
        }

        $ancestors = $this->sosaAncestors($root, 4)['people'];
        $map       = [];

        foreach (self::SOSA_STAR_COLORS as $number => $color) {
            if (!isset($ancestors[$number]) || !$ancestors[$number]->canShowName()) {
                continue;
            }

            // Nom en texte brut, sans balises,
            // avec une espace entre les balises collées.
            $name = strip_tags((string) preg_replace('/></', '> <', $ancestors[$number]->fullName()));
            $name = str_replace('++', '', $name);
            $name = trim((string) preg_replace('/\s+/', ' ', html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

            if ($name !== '') {
                $map[$name] = ['s' => $number, 'c' => $color];
            }
        }

        if ($map === []) {
            return '';
        }

        $json = (string) json_encode($map, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $script = <<<'JS'
(function () {
  var MAP = __MAP__;
  var names = Object.keys(MAP).sort(function (a, b) { return b.length - a.length; });
  if (!names.length) { return; }
  var escaped = names.map(function (n) { return n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); });
  var re = new RegExp('(' + escaped.join('|') + ')', 'g');

  function mark() {
    var root = document.querySelector('.accueil');
    if (!root) { return; }
    var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
      acceptNode: function (n) {
        if (!n.nodeValue || !n.nodeValue.trim()) { return NodeFilter.FILTER_REJECT; }
        var p = n.parentNode;
        if (!p || p.nodeName === 'SCRIPT' || p.nodeName === 'STYLE') { return NodeFilter.FILTER_REJECT; }
        if (p.closest && p.closest('.cb-sosa')) { return NodeFilter.FILTER_REJECT; }
        return NodeFilter.FILTER_ACCEPT;
      }
    });
    var nodes = [];
    while (walker.nextNode()) { nodes.push(walker.currentNode); }
    nodes.forEach(function (n) {
      var text = n.nodeValue;
      re.lastIndex = 0;
      if (!re.test(text)) { return; }
      re.lastIndex = 0;
      var frag = document.createDocumentFragment();
      var last = 0, m;
      while ((m = re.exec(text)) !== null) {
        if (m.index > last) { frag.appendChild(document.createTextNode(text.slice(last, m.index))); }
        var info = MAP[m[1]];
        var span = document.createElement('span');
        span.className = 'cb-sosa';
        span.setAttribute('data-sosa', info.s);
        span.title = 'Sosa ' + info.s;
        span.style.color = info.c;
        span.textContent = '\u2605 ' + m[1];
        frag.appendChild(span);
        last = m.index + m[1].length;
      }
      if (last < text.length) { frag.appendChild(document.createTextNode(text.slice(last))); }
      n.parentNode.replaceChild(frag, n);
    });
  }

  function start() {
    mark();
    // Le contenu de l'accueil peut arriver après (injections d'autres modules) :
    // on surveille quelques secondes, puis on arrête.
    var observer = new MutationObserver(mark);
    observer.observe(document.body, { childList: true, subtree: true });
    setTimeout(function () { observer.disconnect(); }, 8000);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
JS;

        return '<script>' . str_replace('__MAP__', $json, $script) . '</script>';
    }

    /* ---------------------------------------------------------------------
     * PAGES DE LIGNÉE (ancêtres / descendants) ET ONGLET
     * ------------------------------------------------------------------ */

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Routes des fichiers statiques du module (CSS, JS). Deux cas selon
        // l'hébergement : avec réécriture d'URL, la destination est dans le
        // chemin (/ppds/...); sans réécriture (Free), elle est dans le
        // paramètre de requête « route » (?route=%2Fppds%2Fppds-accueil.css).
        $target = $request->getUri()->getPath() . ' ' . (string) ($request->getQueryParams()['route'] ?? '');

        if (str_contains($target, 'ppds-accueil.css')) {
    return $this->staticResponse('css/ppds-accueil.css', 'text/css; charset=UTF-8');
}

        if (str_contains($target, 'ppds-accueil.js')) {
    return response((string) file_get_contents(__DIR__ . '/resources/js/ppds-accueil.js'))
        ->withHeader('Content-Type', 'application/javascript; charset=UTF-8')
        ->withHeader('Cache-Control', 'public, max-age=3600');
}

        // Feuilles de style du thème embarqué (?f=base|sepia). Contenu
        // embarqué dans le module : aucun fichier tiers nécessaire.
        if (str_contains($target, 'ppds-fw-css')) {
            $f = (string) ($request->getQueryParams()['f'] ?? 'base');

            $map = [
                'base'  => self::FW_CSS_BASE,
                'sepia' => self::FW_CSS_SEPIA,
            ];

            return response($map[$f] ?? self::FW_CSS_BASE)
                ->withHeader('Content-Type', 'text/css; charset=UTF-8')
                ->withHeader('Cache-Control', 'public, max-age=3600');
        }

        // Anciennes URLs numérotées : redirection vers la page guidée
        // du même numéro (les liens et favoris restent valides).
        if ($request->getAttribute('n') !== null) {
            $legacy_tree = $request->getAttribute('tree');
            $tree_name   = $legacy_tree instanceof Tree ? $legacy_tree->name() : '';

            return redirect($this->ppdsUrl(self::ROUTE_PAGE_URL, [
                'tree' => $tree_name,
                'p'    => (int) $request->getAttribute('n'),
            ]));
        }

        // Pages guidées : affichage (/ppds-page/{p}) et administration
        // (/ppds-pages-admin, GET = formulaire, POST = enregistrement).
        if ($request->getAttribute('p') !== null) {
            return $this->pageShow($request);
        }

        if (str_contains($target, '/ppds-pages-admin')) {
            return $request->getMethod() === 'POST'
                ? $this->pagesAdminSave($request)
                : $this->pagesAdminShow($request);
        }

        $tree = Validator::attributes($request)->tree();

        // Aiguillage fiable : les pages de lignée portent un attribut « xref »
        // (/ppds-lignee/{xref}/{type}) ; la route du choix, non. On ne se fie
        // pas à l'objet route (variable selon le routeur).
        $is_lignee = $request->getAttribute('xref') !== null;

        if (!$is_lignee) {
            return $request->getMethod() === 'POST'
                ? $this->chooseSubmit($request, $tree)
                : $this->chooseReset($request, $tree);
        }

        // Pages réservées aux membres : un visiteur est invité à se connecter,
        // puis revient automatiquement sur la page demandée.
        if (!Auth::check()) {
            return redirect(route(LoginPage::class, [
                'tree' => $tree->name(),
                'url'  => (string) $request->getUri(),
            ]));
        }

        $xref = Validator::attributes($request)->isXref()->string('xref');
        $type = Validator::attributes($request)->string('type');

        $person = Registry::individualFactory()->make($xref, $tree);

        if (
            !$person instanceof Individual
            || !$person->canShow()
            || !in_array($type, ['ancestors', 'descendants'], true)
        ) {
            throw new HttpNotFoundException('Cette page n’existe pas ou vous n’avez pas le droit de la voir.');
        }

        $ancestors = $type === 'ancestors';
        $default   = $ancestors ? self::LIGNEE_GEN_ANCESTORS : self::LIGNEE_GEN_DESCENDANTS;
        $max       = $ancestors ? 25 : 40;
        $generations = Validator::queryParams($request)->isBetween(1, $max)->integer('g', $default);

        $name = $this->displayName($person);

        try {
            $content = $ancestors
                ? $this->ancestorsHtml($person, $generations)
                : $this->descendantsHtml($person, $generations);

            if (trim($content) === '') {
                $content = '<p class="alert alert-info">Aucune donnée à afficher pour cette personne.</p>';
            }
        } catch (\Throwable $exception) {
            $content = '<div class="alert alert-danger"><strong>Erreur PPDS :</strong> '
                . e($exception->getMessage()) . '<br><small>'
                . e(basename($exception->getFile()) . ':' . $exception->getLine()) . '</small></div>';
        }

        if ($ancestors) {
            $title = 'Ancêtres de ' . $name;
            $body  = $content;
            $other = ['descendants', 'Voir les descendants'];
            $steps = [4, 8, 12, 16, 20];
        } else {
            $title = 'Descendants de ' . $name;
            $body  = $content;
            $other = ['ancestors', 'Voir les ancêtres'];
            $steps = [3, 5, 10, 15, 25];
        }

        $choices = [];

        $base      = $this->lineageUrl($person, $type) ?? $person->url();
        $separator = str_contains($base, '?') ? '&' : '?';

        foreach ($steps as $step) {
            $choices[] = ['label' => $step . ' gén.', 'url' => $base . $separator . 'g=' . $step, 'current' => $step === $generations];
        }

        $toolbar = '<div class="ppds-toolbar ppds-noprint">';

        // Impression et lien vers la fiche : réservés aux membres connectés.
        if (Auth::check()) {
            $toolbar .= $this->printButton();
        }

        $toolbar .= '<a class="btn btn-outline-secondary" href="' . e($this->lineageUrl($person, $other[0]) ?? $person->url()) . '">' . e($other[1]) . '</a>';

        if (Auth::check()) {
            $toolbar .= '<a class="btn btn-outline-secondary" href="' . e($person->url()) . '">Fiche</a>';
        }

        $toolbar .= '<span class="ms-2">Profondeur :</span>';

        foreach ($choices as $choice) {
            $toolbar .= '<a class="btn btn-sm ' . ($choice['current'] ? 'btn-secondary' : 'btn-outline-secondary') . '" href="' . e($choice['url']) . '">' . e($choice['label']) . '</a>';
        }

        $toolbar .= '</div>';

        $html = '<style>' . self::LIGNEE_CSS . '</style>'
            . '<div class="ppds-lignee">'
            . '<h2 class="wt-page-title">' . e($title) . '</h2>'
            . $toolbar
            . $body
            . '</div>';

        return response(view('layouts/default', [
            'content' => $html,
            'request' => $request,
            'title'   => $title,
            'tree'    => $tree,
        ]));
    }

    /**
     * Bouton « Imprimer » (membres connectés) : n'imprime QUE la lignée,
     * dans un document isolé, pas le reste de la fiche ou de la page.
     */
    private function printButton(): string
    {
        $css = (string) json_encode(self::PRINT_CSS, JSON_UNESCAPED_UNICODE);

        $js = "(function(b){var a=b.closest('.ppds-lignee');if(!a){window.print();return;}"
            . "var c=a.cloneNode(true);c.querySelectorAll('.ppds-noprint').forEach(function(n){n.remove();});"
            . "var f=document.createElement('iframe');f.style.cssText='position:fixed;right:0;bottom:0;width:0;height:0;border:0;';"
            . "document.body.appendChild(f);var d=f.contentWindow.document;d.open();"
            . "d.write('<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>'+document.title+'</title><style>'+" . $css . "+'</style></head><body>'+c.innerHTML+'</body></html>');"
            . "d.close();setTimeout(function(){f.contentWindow.focus();f.contentWindow.print();"
            . "setTimeout(function(){f.remove();},1500);},250);})(this)";

        return '<button type="button" class="btn btn-sm btn-primary ppds-noprint" onclick="' . e($js) . '">🖨️ Imprimer</button>';
    }

    public function tabTitle(): string
    {
        return 'Lignée';
    }

    public function defaultTabOrder(): int
    {
        return 9;
    }

    public function hasTabContent(Individual $individual): bool
    {
        // L'onglet n'existe que pour les membres connectés.
        if (!Auth::check()) {
            return false;
        }

        return $individual->childFamilies()->count() > 0
            || $individual->spouseFamilies()->count() > 0;
    }

    public function isGrayedOut(Individual $individual): bool
    {
        return false;
    }

    public function canLoadAjax(): bool
    {
        return true;
    }

    public function getTabContent(Individual $individual): string
    {
        $up   = $this->lineageUrl($individual, 'ancestors') ?? '#';
        $down = $this->lineageUrl($individual, 'descendants') ?? '#';

        $html = '<style>' . self::LIGNEE_CSS . '</style><div class="ppds-lignee">'
            . (Auth::check() ? '<p class="ppds-noprint">' . $this->printButton() . '</p>' : '');

        if ($individual->childFamilies()->count() > 0) {
            $html .= '<h4>Ancêtres</h4>'
                . $this->ancestorsHtml($individual, self::TAB_GEN_ANCESTORS)
                . '<p><a href="' . e($up) . '">Voir la page complète des ancêtres</a></p>';
        }

        if ($individual->spouseFamilies()->count() > 0) {
            $html .= '<h4>Descendants</h4>'
                . $this->descendantsHtml($individual, self::TAB_GEN_DESCENDANTS)
                . '<p><a href="' . e($down) . '">Voir la page complète des descendants</a></p>';
        }

        return $html . '</div>';
    }

    /**
     * Descendance génération par génération, avec conjoints et enfants.
     * v0.1.0 : chaque personne porte l'étoile de la couleur de sa branche.
     * v0.1.1 : l'étoile n'est mise QUE sur la lignée directe Sosa de l'arbre
     * (pas sur les collatéraux et cousins).
     */
    private function descendantsHtml(Individual $root, int $max_generations): string
    {
        $html       = '';
        $sosa_line  = $this->sosaLineColors($root->tree());
        $line_color = static fn (Individual $p): string|null => $sosa_line[$p->xref()] ?? null;
        $generation = [$root->xref() => $root];
        $seen       = [$root->xref() => true];
        $count      = 0;
        $truncated  = false;

        for ($g = 1; $g <= $max_generations && $generation !== []; $g++) {
            $next  = [];
            $html .= '<section class="ppds-gen"><h3>Génération ' . $g . '</h3><ol>';

            foreach ($generation as $person) {
                if ($count++ >= self::LIGNEE_MAX_PEOPLE) {
                    $truncated = true;
                    break 2;
                }

                $html .= '<li class="ppds-person">' . $this->branchStar($line_color($person)) . $this->personBlock($person);

                // Une seule union par conjoint : les familles en double (même couple)
                // sont fusionnées à l'affichage, et chaque enfant n'apparaît qu'une fois.
                $unions = [];

                foreach ($person->spouseFamilies() as $family) {
                    $spouse = $family->spouse($person);
                    $key    = $spouse instanceof Individual ? $spouse->xref() : 'inconnu-' . $family->xref();

                    $unions[$key] ??= ['families' => [], 'children' => []];
                    $unions[$key]['families'][] = $family;

                    foreach ($family->children() as $child) {
                        if ($child instanceof Individual) {
                            $unions[$key]['children'][$child->xref()] = $child;
                        }
                    }
                }

                foreach ($unions as $union) {
                    $html .= '<div class="ppds-union">' . $this->unionHtml($union['families'], $person);

                    if ($union['children'] !== []) {
                        $html .= '<ul class="ppds-children">';

                        foreach ($union['children'] as $child) {
                            $html .= '<li>' . $this->branchStar($line_color($child)) . $this->sourceIndicatorHtml($child) . $this->personName($child)
                                . ' <span class="ppds-years">' . e($this->lifespanText($child)) . '</span>';

                            if (isset($seen[$child->xref()])) {
                                $html .= ' <span class="ppds-seen">(déjà cité)</span>';
                            } else {
                                $seen[$child->xref()]  = true;
                                $next[$child->xref()] = $child;
                            }

                            $html .= '</li>';
                        }

                        $html .= '</ul>';
                    }

                    $html .= '</div>';
                }

                $html .= '</li>';
            }

            $html .= '</ol></section>';
            $generation = $next;
        }

        if ($truncated) {
            $html .= '<p class="alert alert-warning">Limite d’affichage atteinte (' . self::LIGNEE_MAX_PEOPLE . ' personnes).</p>';
        }

        return $html;
    }

    /**
     * Ascendance génération par génération, numérotée Sosa.
     * v0.1.0 : étoile de la couleur de la branche (Sosa 8 et au-delà).
     */
    private function ancestorsHtml(Individual $root, int $max_generations): string
    {
        $sosa = $this->sosaAncestors($root, $max_generations)['people'];
        ksort($sosa);

        // Étoile de branche : couleur définie par rapport à la RACINE DE
        // L'ARBRE (X160 / PEDIGREE_ROOT_ID), pas par rapport au numérotage
        // local de la personne affichée. Toute la chaîne d'ancêtres entre
        // la personne affichée et le de cujus est donc étoilée.
        $sosa_line = $this->sosaLineColors($root->tree());

        $html    = '';
        $current = 0;
        $first   = [];

        foreach ($sosa as $number => $person) {
            $generation = strlen(decbin($number));
            $star       = $this->branchStar($sosa_line[$person->xref()] ?? null);

            if ($generation !== $current) {
                if ($current !== 0) {
                    $html .= '</ol></section>';
                }

                $html   .= '<section class="ppds-gen"><h3>Génération ' . $generation . '</h3><ol>';
                $current = $generation;
            }

            $xref  = $person->xref();
            $badge = '<span class="ppds-sosa" title="Numéro Sosa-Stradonitz">' . $number . '</span>';

            if (isset($first[$xref])) {
                $html .= '<li class="ppds-person">' . $star . $badge . $this->sourceIndicatorHtml($person) . $this->personName($person)
                    . ' <span class="ppds-seen">(déjà cité : Sosa ' . $first[$xref] . ')</span></li>';
                continue;
            }

            $first[$xref] = $number;

            $html .= '<li class="ppds-person">' . $star . $badge . $this->personBlock($person);

            // Le père (numéro pair) est présenté avec son union avec la mère.
            if ($number % 2 === 0 && $number > 1 && isset($sosa[$number + 1])) {
                $child = $sosa[intdiv($number, 2)];

                foreach ($child->childFamilies() as $family) {
                    $html .= '<div class="ppds-union">' . $this->unionHtml([$family], $person) . '</div>';
                    break;
                }
            }

            $html .= '</li>';
        }

        if ($current !== 0) {
            $html .= '</ol></section>';
        }

        return $html;
    }

    /**
     * Nom + naissance + décès.
     */
    private function personBlock(Individual $person): string
    {
        $html = $this->sourceIndicatorHtml($person)
            . '<span class="ppds-name">' . $this->personName($person) . '</span>';

        $born = $this->eventPhrase($person, ['BIRT', 'CHR', 'BAPM'], $person->sex() === 'F' ? 'Née' : ($person->sex() === 'M' ? 'Né' : 'Né(e)'));
        $died = $this->eventPhrase($person, ['DEAT', 'BURI'], $person->sex() === 'F' ? 'Décédée' : ($person->sex() === 'M' ? 'Décédé' : 'Décédé(e)'));

        $lines = array_filter([$born, $died], static fn (string $l): bool => $l !== '');

        if ($lines !== []) {
            $html .= '<div class="ppds-dates">' . implode(' — ', $lines) . '</div>';
        }

        return $html;
    }

    /**
     * « Union avec X — Mariage : date, lieu ».
     * Plusieurs familles du même couple donnent une seule ligne
     * (mariages distincts séparés par « ; »).
     *
     * @param list<Family> $families
     */
    private function unionHtml(array $families, Individual $person): string
    {
        $spouse = $families[0]->spouse($person);

        $who = $spouse instanceof Individual
            ? $this->sourceIndicatorHtml($spouse) . $this->personName($spouse)
            : '<em>conjoint(e) inconnu(e)</em>';

        $mariages = [];

        foreach ($families as $family) {
            $mariage = $this->eventPhrase($family, ['MARR'], 'Mariage');

            if ($mariage !== '') {
                $mariages[$mariage] = true;
            }
        }

        $html = 'Union avec ' . $who;

        if ($mariages !== []) {
            $html .= ' — ' . implode(' ; ', array_keys($mariages));
        }

        return $html;
    }

    /**
     * « Libellé : date, lieu » pour le premier fait visible parmi les balises.
     *
     * @param list<string> $tags
     */
    private function eventPhrase(GedcomRecord $record, array $tags, string $label): string
    {
        foreach ($record->facts($tags) as $fact) {
            if (!$fact->canShow()) {
                continue;
            }

            $parts = [];

            if ($fact->date()->isOK()) {
                $parts[] = e($fact->date()->display());
            }

            if ($fact->place()->gedcomName() !== '') {
                $parts[] = e($fact->place()->shortName());
            }

            if ($parts !== []) {
                return e($label) . ' : ' . implode(', ', $parts);
            }
        }

        return '';
    }

    private function personName(Individual $person): string
    {
        if (!$person->canShowName()) {
            return '<span class="text-muted">Confidentiel</span>';
        }

        // Lien vers la fiche : réservé aux membres connectés.
        if (!Auth::check()) {
            return $person->fullName();
        }

        return '<a href="' . e($person->url()) . '">' . $person->fullName() . '</a>';
    }

    private function lifespanText(Individual $person): string
    {
        return $person->canShowName() ? strip_tags($person->lifespan()) : '';
    }

    /* ---------------------------------------------------------------------
     * ASCENDANCE / DESCENDANCE
     * ------------------------------------------------------------------ */

    /**
     * Retrouver le véritable XREF webtrees (tolère les zéros initiaux).
     */
    private function resolveIndividualXref(Tree $tree, string $xref): ?string
    {
        // Cache par requête : appelé depuis visitorXref() à chaque rendu de
        // bloc ; le repli (scan de tous les XREF) ne doit pas se répéter.
        static $cache = [];

        $key = $tree->id() . '|' . $xref;

        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        return $cache[$key] = $this->resolveIndividualXrefUncached($tree, $xref);
    }

    private function resolveIndividualXrefUncached(Tree $tree, string $xref): ?string
    {
        try {
            $exists = DB::table('individuals')
                ->where('i_file', '=', $tree->id())
                ->where('i_id', '=', $xref)
                ->value('i_id');

            if (is_string($exists) && $exists !== '') {
                return $exists;
            }
        } catch (\Throwable) {
            return null;
        }

        if (!preg_match('/^([A-Za-z]+)0*(\d+)$/', $xref, $matches)) {
            return null;
        }

        $prefix = strtoupper($matches[1]);
        $number = ltrim($matches[2], '0');

        if ($number === '') {
            $number = '0';
        }

        try {
            $candidates = DB::table('individuals')
                ->where('i_file', '=', $tree->id())
                ->pluck('i_id');

            foreach ($candidates as $candidate_xref) {
                if (!is_string($candidate_xref)) {
                    continue;
                }

                if (!preg_match('/^([A-Za-z]+)0*(\d+)$/', $candidate_xref, $candidate)) {
                    continue;
                }

                $candidate_number = ltrim($candidate[2], '0');

                if ($candidate_number === '') {
                    $candidate_number = '0';
                }

                if (strtoupper($candidate[1]) === $prefix && $candidate_number === $number) {
                    return $candidate_xref;
                }
            }
        } catch (\Throwable) {
            return null;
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
    private function sosaAncestors(Individual $root, int $generations): array
    {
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

            foreach ($person->childFamilies() as $family) {
                $family_count++;
                $first_family ??= $family;
            }

            if ($family_count > 1 && $number < 8) {
                $ambiguous[] = 'Sosa ' . $number . ' (' . $person->xref() . ')';
            }

            if ($first_family === null) {
                continue;
            }

            $father = $first_family->husband();
            $mother = $first_family->wife();

            if ($father instanceof Individual) {
                $people[$number * 2] = $father;
                $queue[]             = $number * 2;
            }

            if ($mother instanceof Individual) {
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
    private function paternalFounder(Individual $person): Individual
    {
        $visited = [$person->xref() => true];

        while (count($visited) < self::MAX_ANCESTORS) {
            $father = null;

            foreach ($person->childFamilies() as $family) {
                $husband = $family->husband();

                if ($husband instanceof Individual) {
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
    private function descendants(Individual $root, int $maximum): array
    {
        $queue       = [$root];
        $visited     = [$root->xref() => true];
        $descendants = [];

        while ($queue !== [] && count($descendants) < $maximum) {
            /** @var Individual $person */
            $person = array_shift($queue);

            foreach ($person->spouseFamilies() as $family) {
                foreach ($family->children() as $child) {
                    if (!$child instanceof Individual) {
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

    /* ---------------------------------------------------------------------
     * AFFICHAGE DES NOMS
     * ------------------------------------------------------------------ */

    /**
     * Nom en texte brut (légende) ; « Confidentiel » pour les vivants masqués.
     */
    private function displayName(Individual $person): string
    {
        return $person->canShowName() ? strip_tags($person->fullName()) : 'Confidentiel';
    }

    /**
     * Nom avec lien vers la fiche, réservé aux visiteurs connectés.
     */
    private function displayLinkedName(Individual $person): string
    {
        if (Auth::check() && $person->canShowName()) {
            return $person->fullName();
        }

        return '<span class="text-muted">Confidentiel</span>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
};