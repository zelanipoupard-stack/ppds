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

trait PpdsHomeBlockTrait
{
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
        $families = array_values(array_filter(
            $families,
            static fn (Family $family): bool => $family->canShow() && $family->canShowName()
        ));

        if ($families === []) {
            return '';
        }

        $spouse = $families[0]->spouse($person);

        $who = $spouse instanceof Individual && $spouse->canShow() && $spouse->canShowName()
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
}
