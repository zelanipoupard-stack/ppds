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

trait PpdsLineageTrait
{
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

    /**
     * Descendance génération par génération, avec conjoints et enfants.
     * v0.1.0 : chaque personne porte l'étoile de la couleur de sa branche.
     * v0.1.1 : l'étoile n'est mise QUE sur la lignée directe Sosa de l'arbre
     * (pas sur les collatéraux et cousins).
     */
    private function descendantsHtml(Individual $root, int $max_generations): string
    {
        if (!$root->canShow() || !$root->canShowName()) {
            return '';
        }

        $html       = '';
        $sosa_line  = $this->sosaLineColors($root->tree());
        $line_color = static fn (Individual $p): string|null => $sosa_line[$p->xref()] ?? null;
        $generation = [$root->xref() => $root];
        $seen       = [$root->xref() => true];
        $count      = 0;
        $truncated  = false;

        for ($g = 1; $g <= $max_generations && $generation !== []; $g++) {
            $next = [];
            $generation = array_filter(
                $generation,
                static fn ($person): bool => $person instanceof Individual && $person->canShow() && $person->canShowName()
            );

            if ($generation === []) {
                continue;
            }

            $html .= '<section class="ppds-gen"><h3>Génération ' . $g . '</h3><ol>';

            foreach ($generation as $person) {
                if (!$person->canShow() || !$person->canShowName()) {
                    continue;
                }

                if ($count++ >= self::LIGNEE_MAX_PEOPLE) {
                    $truncated = true;
                    break 2;
                }

                $html .= '<li class="ppds-person">' . $this->branchStar($line_color($person)) . $this->personBlock($person);

                // Une seule union par conjoint : les familles en double (même couple)
                // sont fusionnées à l'affichage, et chaque enfant n'apparaît qu'une fois.
                $unions = [];

                foreach ($person->spouseFamilies() as $family) {
                    if (!$family->canShow() || !$family->canShowName()) {
                        continue;
                    }

                    $spouse = $family->spouse($person);
                    $key    = $spouse instanceof Individual ? $spouse->xref() : 'inconnu-' . $family->xref();

                    $unions[$key] ??= ['families' => [], 'children' => []];
                    $unions[$key]['families'][] = $family;

                    foreach ($family->children() as $child) {
                        if ($child instanceof Individual && $child->canShow() && $child->canShowName()) {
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
        if (!$root->canShow() || !$root->canShowName()) {
            return '';
        }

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
            if (!$person->canShow() || !$person->canShowName()) {
                continue;
            }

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
                    if (!$family->canShow() || !$family->canShowName()) {
                        continue;
                    }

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
}
