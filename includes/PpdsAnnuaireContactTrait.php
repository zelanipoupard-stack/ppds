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

trait PpdsAnnuaireContactTrait
{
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
}
