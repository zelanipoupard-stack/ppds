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

trait PpdsContactViewTrait
{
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

        if ($shown === []) {
            return '';
        }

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
}
