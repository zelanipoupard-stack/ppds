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

trait PpdsVisitorTrait
{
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
}
