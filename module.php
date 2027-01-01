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
 * Installation : copier le dossier dans modules_v4/ppds/ (module.php + includes/ + resources/),
 * activer le module, vider le cache, puis régler « PPDS — Préférences » et « Administrer les pages guidées ».
 */

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Menu;
use Fisharebest\Webtrees\View;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Module\AbstractModule;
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
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;


// Étend MinimalTheme (et non AbstractModule) : ppds est aussi un THÈME
// (ModuleThemeInterface hérité) — le thème est embarqué,
// aucun module tiers n'est nécessaire.
require_once __DIR__ . '/includes/PpdsSosaTrait.php';
require_once __DIR__ . '/includes/PpdsThemeTrait.php';
require_once __DIR__ . '/includes/PpdsPagesListTrait.php';
require_once __DIR__ . '/includes/PpdsPagesAdminTrait.php';
require_once __DIR__ . '/includes/PpdsContactLinksTrait.php';
require_once __DIR__ . '/includes/PpdsUploadsTrait.php';
require_once __DIR__ . '/includes/PpdsMissingTrait.php';
require_once __DIR__ . '/includes/PpdsStatisticsTrait.php';
require_once __DIR__ . '/includes/PpdsStatisticsExtendedTrait.php';
require_once __DIR__ . '/includes/PpdsAnnuaireScanTrait.php';
require_once __DIR__ . '/includes/PpdsAnnuairePageTrait.php';
require_once __DIR__ . '/includes/PpdsAnnuaireAddressTrait.php';
require_once __DIR__ . '/includes/PpdsAnnuaireContactTrait.php';
require_once __DIR__ . '/includes/PpdsHttpTrait.php';
require_once __DIR__ . '/includes/PpdsSidebarTrait.php';
require_once __DIR__ . '/includes/PpdsHomeBlockTrait.php';
require_once __DIR__ . '/includes/PpdsVisitorTrait.php';
require_once __DIR__ . '/includes/PpdsMapTrait.php';
require_once __DIR__ . '/includes/PpdsLineageTrait.php';
require_once __DIR__ . '/includes/PpdsHomeScriptsTrait.php';
require_once __DIR__ . '/includes/PpdsBranchesViewTrait.php';
require_once __DIR__ . '/includes/PpdsContactViewTrait.php';
require_once __DIR__ . '/includes/PpdsChartsTrait.php';
require_once __DIR__ . '/includes/PpdsTabTrait.php';
require_once __DIR__ . '/includes/PpdsPersonTrait.php';

return new class extends MinimalTheme implements ModuleCustomInterface, ModuleBlockInterface, ModuleTabInterface, ModuleFooterInterface, ModuleGlobalInterface, ModuleMenuInterface, ModuleSidebarInterface, ModuleConfigInterface, RequestHandlerInterface
{
    use ModuleCustomTrait;
    use ModuleBlockTrait;
    use ModuleConfigTrait;
    use ModuleTabTrait;
    use ModuleFooterTrait;
    use ModuleGlobalTrait;
    use ModuleMenuTrait;
    use PpdsSosaTrait;
    use PpdsThemeTrait;
    use PpdsPagesListTrait;
    use PpdsPagesAdminTrait;
    use PpdsContactLinksTrait;
    use PpdsUploadsTrait;
    use PpdsMissingTrait;
    use PpdsStatisticsTrait;
    use PpdsStatisticsExtendedTrait;
    use PpdsAnnuaireScanTrait;
    use PpdsAnnuairePageTrait;
    use PpdsAnnuaireAddressTrait;
    use PpdsAnnuaireContactTrait;
    use PpdsHttpTrait;
    use PpdsSidebarTrait;
    use PpdsHomeBlockTrait;
    use PpdsVisitorTrait;
    use PpdsMapTrait;
    use PpdsLineageTrait;
    use PpdsHomeScriptsTrait;
    use PpdsBranchesViewTrait;
    use PpdsContactViewTrait;
    use PpdsChartsTrait;
    use PpdsTabTrait;
    use PpdsPersonTrait;

    private const string PPDS_MODULE_ROOT = __DIR__;

    private const string VERSION = '1.0.0';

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
    private const string PPDS_ROUTE_SETTINGS_NAME = 'ppds-site-settings';
    private const string PPDS_ROUTE_SETTINGS_POST_NAME = 'ppds-site-settings-post';
    private const string PPDS_ROUTE_SETTINGS_URL  = '/tree/{tree}/ppds-site-settings';
    private const string PPDS_ROUTE_APPEARANCE_NAME = 'ppds-appearance';
    private const string PPDS_ROUTE_APPEARANCE_POST_NAME = 'ppds-appearance-post';
    private const string PPDS_ROUTE_APPEARANCE_URL  = '/tree/{tree}/ppds-appearance';
    private const string ROUTE_STATISTICS_NAME = 'ppds-statistics';
    private const string ROUTE_STATISTICS_URL = '/tree/{tree}/ppds-statistiques';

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

            if ((string) $this->getPreference(self::PREF_FAMILY_PARENTS_LAST, '') === '1') {
                View::registerCustomView('::modules/family_nav/sidebar', $this->name() . '::sidebar-parents-last');
            }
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
            'route réglages du site' => fn (): bool => $routes->get(self::PPDS_ROUTE_SETTINGS_NAME, self::PPDS_ROUTE_SETTINGS_URL, $this) !== null,
            'route réglages du site (POST)' => fn (): bool => $routes->post(self::PPDS_ROUTE_SETTINGS_POST_NAME, self::PPDS_ROUTE_SETTINGS_URL, $this) !== null,
            'route apparence du site' => fn (): bool => $routes->get(self::PPDS_ROUTE_APPEARANCE_NAME, self::PPDS_ROUTE_APPEARANCE_URL, $this) !== null,
            'route apparence du site (POST)' => fn (): bool => $routes->post(self::PPDS_ROUTE_APPEARANCE_POST_NAME, self::PPDS_ROUTE_APPEARANCE_URL, $this) !== null,
            'route statistiques' => fn (): bool => $routes->get(self::ROUTE_STATISTICS_NAME, self::ROUTE_STATISTICS_URL, $this) !== null,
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
     * feuilles de style ci-dessous (base + palette choisie).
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
     * Adapte le schéma Bootstrap à la palette publique.
     */
    public function bootstrapColorScheme(): string
    {
        $palette = $this->fwPalette();

        if ($palette === 'custom') {
            return $this->fwIsDark($this->publicColors()['background']) ? 'dark' : 'light';
        }

        return $palette === 'dark' ? 'dark' : 'light';
    }

    /**
     * Menu d'en-tête : items du thème minimal, SANS sélecteur de palette.
     * Le thème public est réglé dans l’administration PPDS.
     *
     * @param Tree|null $tree
     *
     * @return array<Menu>
     */
    public function userMenu(Tree|null $tree): array
    {
        return parent::userMenu($tree);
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

            if (Auth::isAdmin()) {
                $member_items[] = new Menu(
                    I18N::translate('Apparence du site'),
                    $this->ppdsUrl(self::PPDS_ROUTE_APPEARANCE_URL, ['tree' => $tree->name()]),
                    '',
                    ['rel' => 'nofollow']
                );
            }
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




    /**
     * Réglages du site (préférences du module, éditables dans l'admin des
     * pages guidées) : mail de contact, page guidée « Fiche de
     * renseignement », lien « Statistiques » du pied de page.
     */

    private const string PREF_CONTACT_EMAIL = 'ppds_contact_email';
    private const string PREF_PUBLIC_PALETTE = 'ppds_public_palette';
    private const string PREF_PUBLIC_COLORS = 'ppds_public_colors';
    private const string PREF_VISUAL_HIDE_ENABLED = 'ppds_visual_hide_enabled';
    private const string PREF_VISUAL_HIDE_RELATION_FACTS = 'ppds_visual_hide_relation_facts';
    private const string PREF_VISUAL_HIDE_SHOW_RELATIVES = 'ppds_visual_hide_show_relatives';
    private const string PREF_VISUAL_HIDE_HEADER_SEARCH = 'ppds_visual_hide_header_search';
    private const string PREF_FAMILY_PARENTS_LAST = 'ppds_family_parents_last';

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
    private const string PREF_STATS_PAGE_ENABLED = 'ppds_stats_page_enabled';
    private const string PREF_STATS_SURVIVAL_YEAR = 'ppds_stats_survival_year';
    private const string PREF_STATS_VISIBILITY_PREFIX = 'ppds_stats_v_';
    private const string PREF_STATS_VISIBILITY_LEGACY_PREFIX = 'ppds_stats_visibility_';
    private const array STATISTICS_VISIBILITY_DEFAULTS = [
        'individuals' => 'members',
        'families' => 'members',
        'generations' => 'public',
        'ages' => 'members',
        'names' => 'members',
        'calendar' => 'members',
        'places' => 'members',
        'marriages' => 'members',
        'health' => 'members',
        'quality' => 'members',
        'sources' => 'members',
        'branches' => 'members',
        'same_name' => 'members',
        'names_sex' => 'members',
        'local' => 'members',
        'spouses' => 'members',
        'grand_age' => 'members',
        'childless' => 'members',
        'records' => 'members',
        'name_records' => 'members',
        'mobility' => 'members',
        'calendar_records' => 'members',
        'tree_structure' => 'members',
        'acts_sources' => 'members',
        'professions' => 'members',
        'generation_records' => 'members',
        'technical_records' => 'members',
        'extended_records' => 'members',
    ];











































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

        if ($stats_html === '' && $tree instanceof Tree && $this->ppdsStatisticsPageEnabled()) {
            $stats_html = '<span class="ppds-footer-stats" style="display:inline-flex;align-items:center;gap:.35rem;">'
                . '<a href="' . e($this->ppdsUrl(self::ROUTE_STATISTICS_URL, ['tree' => $tree->name()])) . '" rel="noopener">'
                . e(I18N::translate($stats_label)) . '</a></span>';
        }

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
                . implode(' <span class="ppds-footer-separator">' . $tree_emoji . '</span> ', $pages_items)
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

            $favicon_head = '<link rel="icon" href="' . e($favicon_url) . '"'
                . ' type="' . $type . '">';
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

        return $favicon_head . $css_link . $other_theme_css . $this->visualHidingCss() . <<<'CSS'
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








    private int $sidebar_order = 9999;



    /**
     * Faits gérés par cette barre : aucun (rien à masquer de l'onglet
     * « Faits et évènements »).
     */
    public function supportedFacts(): Collection
    {
        return new Collection();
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
            '<div class="form-text">Utilisé uniquement quand « Contenu affiché » = Texte d’accueil. Jetons webtrees #totalIndividuals#… et jetons PPDS [[individus-arbre]], [[familles-arbre]], [[generations-racine]], [[bienvenue-nom]], [[courrier]], [[telephone]]… pris en charge, avec filtrage de confidentialité.</div>' .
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




    public function tabTitle(): string
    {
        return 'Lignée';
    }

    public function defaultTabOrder(): int
    {
        return 9;
    }




    public function getTabContent(Individual $individual): string
    {
        if (!$individual->canShow() || !$individual->canShowName()) {
            return '';
        }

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















};
