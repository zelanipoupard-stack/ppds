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

trait PpdsPagesListTrait
{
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
}
