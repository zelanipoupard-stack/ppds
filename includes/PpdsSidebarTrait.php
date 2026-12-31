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

trait PpdsSidebarTrait
{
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

    public function getSidebarOrder(): int
    {
        return $this->sidebar_order;
    }

    public function setSidebarOrder(int $sidebar_order): void
    {
        $this->sidebar_order = $sidebar_order;
    }

    /**
     * Y a-t-il quelque chose à afficher pour cet individu ?
     * (Sert aussi à replier proprement la barre quand le module ne peut
     * pas calculer les numéros.)
     */
    public function hasSidebarContent(Individual $individual): bool
    {
        return $individual->canShow() && $individual->canShowName();
    }

    /**
     * Contenu de la barre latérale : numéro Sosa et génération de la
     * personne affichée, calculés à la volée depuis la racine de l'arbre.
     * Signature webtrees 2.2 : Individual seul (l'arbre vient de l'individu).
     */
    public function getSidebarContent(Individual $individual): string
    {
        if (!$individual->canShow() || !$individual->canShowName()) {
            return '';
        }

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
}
