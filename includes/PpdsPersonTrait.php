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

trait PpdsPersonTrait
{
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
                $parts[] = $fact->place()->shortName();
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

    private function ppdsPrivatizeFactGedcom(Fact $fact): string
    {
        $gedcom = "\n" . $fact->gedcom();
        $tree = $fact->record()->tree();
        $access_level = Auth::accessLevel($tree);

        preg_match_all('/\n(\d) (\w+) @([^@\n]+)@/', $gedcom, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $target = Registry::gedcomRecordFactory()->make($match[3], $tree);

            if ($target !== null && $target->canShow($access_level)) {
                continue;
            }

            $level = (int) $match[1];
            $tag = preg_quote($match[2], '/');
            $xref = preg_quote($match[3], '/');
            $prefix = '/\n' . $level . ' ' . $tag . ' @' . $xref . '@';

            if ($level >= 9) {
                $pattern = $prefix . '/';
            } else {
                $pattern = $prefix . '(\n[' . ($level + 1) . '-9].*)*' . '/';
            }

            $gedcom = (string) preg_replace($pattern, '', $gedcom);
        }

        return $gedcom === '' ? '' : substr($gedcom, 1);
    }

    private function ppdsVisibleRecordGedcom(GedcomRecord $record): string
    {
        if (!$record->canShow() || !$record->canShowName()) {
            return '';
        }

        return $record->privatizeGedcom(Auth::accessLevel($record->tree()));
    }

    private function ppdsVisibleRecords(Tree $tree, string $type): array
    {
        static $cache = [];

        $access_level = Auth::accessLevel($tree);
        $key = $type . '|' . $tree->id() . '|' . $access_level;

        if (isset($cache[$key])) {
            return $cache[$key];
        }

        if ($type === 'family') {
            $table = 'families';
            $file_column = 'f_file';
            $id_column = 'f_id';
        } elseif ($type === 'individual') {
            $table = 'individuals';
            $file_column = 'i_file';
            $id_column = 'i_id';
        } else {
            throw new \InvalidArgumentException('Invalid record type');
        }

        $records = [];

        foreach (DB::table($table)->where($file_column, '=', $tree->id())->pluck($id_column) as $xref) {
            $record = $type === 'family'
                ? Registry::familyFactory()->make((string) $xref, $tree)
                : Registry::individualFactory()->make((string) $xref, $tree);

            if ($record !== null && $record->canShow($access_level) && $record->canShowName($access_level)) {
                $records[(string) $record->xref()] = $record;
            }
        }

        return $cache[$key] = $records;
    }

    private function ppdsRecordHasSource(GedcomRecord $record): bool
    {
        if (!$record->canShow() || !$record->canShowName()) {
            return false;
        }

        foreach ($record->facts() as $fact) {
            if (preg_match('/^\d+ SOUR(?:\s|$)/m', $this->ppdsPrivatizeFactGedcom($fact)) === 1) {
                return true;
            }
        }

        return false;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
