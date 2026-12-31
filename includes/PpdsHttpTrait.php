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

trait PpdsHttpTrait
{
    /**
     * Réponse statique générique : sert un fichier du dossier resources/
     * du module avec le bon Content-Type (le module est son propre serveur
     * de fichiers, pas de dépendance à la réécriture d'URL de l'hébergeur).
     */
    private function staticResponse(string $relative_path, string $content_type): ResponseInterface
    {
        $file = self::PPDS_MODULE_ROOT . '/resources/' . $relative_path;

        if (!is_file($file)) {
            throw new HttpNotFoundException('Ressource ppds introuvable : ' . $relative_path);
        }

        return response((string) file_get_contents($file))
            ->withHeader('Content-Type', $content_type)
            ->withHeader('Cache-Control', 'public, max-age=3600');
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
    return response((string) file_get_contents(self::PPDS_MODULE_ROOT . '/resources/js/ppds-accueil.js'))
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
            || !$person->canShowName()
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
}
