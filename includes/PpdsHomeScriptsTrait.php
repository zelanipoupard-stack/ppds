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

trait PpdsHomeScriptsTrait
{
    private function homeInjectionScript(Tree $tree, int $block_id, string $accueil_html): string
    {
        $builders = [
            'cb-stats'               => fn (): string => $this->statsLine($tree),
            'cb-plus-grande-famille' => fn (): string => $this->largestFamiliesLine($tree),
            'cb-nuage-noms'          => fn (): string => $this->surnamesCloud($tree),
            'branches'               => fn (): string => $this->branchesHtml($tree, $block_id),
            'cb-record-vivante-f'    => fn (): string => $this->livingRecord($tree, 'F'),
            'cb-record-vivante-m'    => fn (): string => $this->livingRecord($tree, 'M'),
            'cb-naissance-media'     => fn (): string => $this->birthMediaHtml($tree),
            'cb-date-naissance'      => fn (): string => $this->latestEventDate($tree, 'BIRT'),
            'cb-date-deces'          => fn (): string => $this->latestEventDate($tree, 'DEAT'),
            'ppds-phrase-naissance'  => fn (): string => $this->datePhrase($this->latestEventDate($tree, 'BIRT'), 'né(e)'),
            'ppds-phrase-deces'      => fn (): string => $this->datePhrase($this->latestEventDate($tree, 'DEAT'), 'décédé(e)'),
            'cb-contact-courrier'    => fn (): string => $this->contactMail($block_id),
            'cb-tel'                 => fn (): string => $this->contactPhone($block_id),
            'cb-choisir-individu'    => fn (): string => $this->visitorSummary($tree),
            'cb-bienvenue-nom'       => fn (): string => $this->visitorFirstName($tree),
        ];

        // v1.1.13 : seuls les conteneurs réellement présents dans le HTML du
        // bloc (id="..." direct ou jeton [[...]] du miroir ACCUEIL_TOKEN_TARGETS)
        // sont CALCULÉS. Avant, les 15 builders s'exécutaient à chaque rendu
        // de l'accueil (dont 4 BFS branchStats + 4 requêtes earliestAncestor),
        // même pour un bloc qui n'utilisait que quelques conteneurs.
        $requested = [];

        foreach (array_keys($builders) as $id) {
            if (str_contains($accueil_html, 'id="' . $id . '"')) {
                $requested[$id] = true;
            }
        }

        foreach (self::ACCUEIL_TOKEN_TARGETS as $token => $target) {
            if (str_contains($accueil_html, '[[' . $token . ']]')) {
                $requested[$target] = true;
            }
        }

        $builders = array_intersect_key($builders, $requested);

        if ($builders === []) {
            // Rien à injecter (le HTML personnalisé n'utilise aucun conteneur) :
            // seul le CSS des popups reste utile (jetons déjà remplacés côté serveur).
            return $this->contactCss();
        }

        $targets = [];

        foreach ($builders as $id => $builder) {
            try {
                $html = $builder();
            } catch (\Throwable) {
                $html = '';
            }

            // Cible vide : on la garde quand même (chaîne vide) pour que son jeton disparaisse.
            $targets[$id] = $html;
        }

        $json = (string) json_encode($targets, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $script = <<<'JS'
(function () {
  var TARGETS = __TARGETS__;

  // Jetons texte : [[date-naissance]], [[date-deces]], [[courrier]], [[telephone]].
  // Du texte simple survit toujours à l'éditeur de webtrees (contrairement aux <span>).
  var TOKENS = {
    'derniere-naissance': 'ppds-phrase-naissance',
    'dernier-deces': 'ppds-phrase-deces',
    'date-naissance': 'cb-date-naissance',
    'date-deces': 'cb-date-deces',
    'courrier': 'cb-contact-courrier',
    'telephone': 'cb-tel',
    'bienvenue-nom': 'cb-bienvenue-nom'
  };
  var TOKEN_RE = /\[\[([a-z-]+)\]\]/g;

  function replaceTokens() {
    var root = document.querySelector('.accueil');
    if (!root) { return; }
    var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null);
    var nodes = [];
    while (walker.nextNode()) {
      if (walker.currentNode.nodeValue.indexOf('[[') !== -1) { nodes.push(walker.currentNode); }
    }
    nodes.forEach(function (node) {
      var text = node.nodeValue;
      TOKEN_RE.lastIndex = 0;
      if (!TOKEN_RE.test(text)) { return; }
      TOKEN_RE.lastIndex = 0;
      var frag = document.createDocumentFragment();
      var last = 0, m, changed = false;
      while ((m = TOKEN_RE.exec(text)) !== null) {
        var target = TOKENS[m[1]];
        if (!target) { continue; }               // jeton inconnu : laissé tel quel
        changed = true;
        if (m.index > last) { frag.appendChild(document.createTextNode(text.slice(last, m.index))); }
        var html = TARGETS[target] || '';         // contenu vide : le jeton disparaît
        if (html) {
          var tpl = document.createElement('template');
          tpl.innerHTML = html;
          frag.appendChild(tpl.content);
        }
        last = m.index + m[0].length;
      }
      if (!changed) { return; }                   // rien à remplacer : on ne touche pas au DOM (évite une boucle)
      if (last < text.length) { frag.appendChild(document.createTextNode(text.slice(last))); }
      node.parentNode.replaceChild(frag, node);
    });
  }

  function inject() {
    Object.keys(TARGETS).forEach(function (id) {
      var el = document.getElementById(id);
      if (el && el.getAttribute('data-ppds') !== 'ok') {
        el.setAttribute('data-ppds', 'ok');
        el.innerHTML = TARGETS[id];
      }
    });
    replaceTokens();
  }

  function start() {
    inject();
    // Retour depuis une autre page via le cache du navigateur (bfcache) :
    // les scripts ne sont pas rejoués, on réinjecte les conteneurs à la main.
    window.addEventListener('pageshow', function (e) {
      if (e.persisted) { inject(); }
    });
    var observer = new MutationObserver(inject);
    observer.observe(document.body, { childList: true, subtree: true });
    setTimeout(function () { observer.disconnect(); }, 8000);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
JS;

        // Le JS « arbre interactif plein écran » n'est nécessaire que si le
        // conteneur des branches est calculé (liens onclick ppdsOpenTree).
        $prefix = isset($builders['branches']) ? $this->openTreeJs() : '';

        return $this->contactCss() . '<script>' . $prefix . str_replace('__TARGETS__', $json, $script) . '</script>';
    }

    /* ---- Origine des branches ---- */

    /**
     * Ouvre l'arbre interactif dans un nouvel onglet, en « plein écran CSS ».
     */
    private function openTreeJs(): string
    {
        return <<<'JS'
window.ppdsOpenTree = function (url) {
  var w = window.open(url, '_blank');
  if (!w) { return true; }
  var tries = 0;
  function fullscreen() {
    tries++;
    try {
      var doc = w.document;
      var tree = doc.querySelector('.wt-chart-interactive, #tv_out');
      if (tree) {
        var st = doc.createElement('style');
        st.id = 'ppds-fullscreen-css';
        st.textContent =
          'body{overflow:hidden!important;margin:0!important;}' +
          '.navbar,.nav,.navbar-collapse,header,footer,.wt-footer,.breadcrumbs,.wt-breadcrumbs{display:none!important;}' +
          '.wt-chart-interactive,#tv_out{position:fixed!important;top:0!important;left:0!important;width:100vw!important;height:100vh!important;z-index:2147483000!important;background:#fff!important;margin:0!important;padding:0!important;overflow:auto!important;}';
        doc.head.appendChild(st);
        return;
      }
    } catch (e) {}
    if (tries < 60) { setTimeout(fullscreen, 500); }
  }
  fullscreen();
  return false;
};

JS;
    }

    /**
     * « 🌿 Nos branches » : pour chaque branche configurée, lien vers l'arbre
     * interactif, statistiques au survol du nom, remerciements au survol, et
     * lieu d'origine du plus ancien ancêtre portant chaque patronyme (♂ et ♀).
     */
    private function branchesHtml(Tree $tree, int $block_id): string
    {
        $branches = $this->sosaBranches($tree);

        if ($branches === []) {
            return '';
        }

        $thanks = $this->parseThanks($this->getBlockSetting($block_id, 'thanks', ''));

        foreach ($branches as $key => $branch) {
            $branches[$key]['note'] = $thanks[$branch['sosa']] ?? '';
        }

        $html = '<div style="background:#faf6f0; border:1px solid #e8d9c3; border-radius:8px; padding:15px 20px; margin:20px 0;">'
            . '<h3 style="margin-top:0; color:#c2185b;">🌿 Nos branches</h3>';

        foreach ($branches as $branch) {
            $male   = $this->earliestAncestor($tree, $branch['surn_m'], 'M', false);
            $female = $this->earliestAncestor($tree, $branch['surn_f'], 'F', false);

            $fallback_male   = $this->earliestAncestor($tree, $branch['surn_m'], 'M', true);
            $fallback_female = $this->earliestAncestor($tree, $branch['surn_f'], 'F', true);

            $xref = $branch['xref'];

            // Popup de statistiques au survol du nom de la branche (v0.7.0).
            $founder = $xref !== '' ? Registry::individualFactory()->make($xref, $tree) : null;
            $stats   = $founder instanceof Individual ? $this->branchStats($founder) : null;

            $stats_popup = $stats === null || $stats['individuals'] < 1 ? '' : '<span class="ppds-popup">'
                . I18N::number($stats['generations']) . ' génération(s), '
                . I18N::number($stats['individuals']) . ' individu(s), '
                . I18N::number($stats['families']) . ' famille(s)</span>';

            if ($xref !== '') {
                $url = route('module', ['module' => 'tree', 'action' => 'Chart', 'tree' => $tree->name(), 'xref' => $xref]);

                $link = '<a class="ppds-lien" href="' . e($url) . '" target="_blank" onclick="return window.ppdsOpenTree(this.href);"'
                    . ' style="color:#1a5fb4;" title="Ouvrir l’arbre interactif de la branche en plein écran (nouvel onglet)">'
                    . '<strong>La Branche ' . e($branch['label']) . '</strong></a>';
            } else {
                $link = '<strong>La Branche ' . e($branch['label']) . '</strong>';
            }

            if ($stats_popup !== '') {
                $link = '<span class="ppds-merci ppds-stats" tabindex="0">' . $link . $stats_popup . '</span>';
            }

            $html .= '<p style="margin-bottom:14px;">• ' . $link;

            if ($branch['note'] !== '') {
                $html .= ' — <span class="ppds-merci ppds-thanks" tabindex="0">🙏 Remerciements'
                    . '<span class="ppds-popup">' . str_replace(["\r\n", "\r", "\n"], '<br>', e($branch['note'])) . '</span></span>';
            }

            $html .= '<br>&#x2642; Originaire de ' . $this->originText($male, $fallback_male)
                . '<br>&#x2640; Originaire de ' . $this->originText($female, $fallback_female)
                . '</p>';
        }

        return $html . '</div>';
    }

    /**
     * Statistiques d'une branche, calculées depuis l'ancêtre souche :
     * générations (la souche = génération 1), individus et familles.
     *
     * Comptage limité aux personnes et familles visibles pour l’utilisateur courant.
     *
     * @return array{generations:int, individuals:int, families:int}
     */
    private function branchStats(Individual $founder): array
    {
        if (!$founder->canShow() || !$founder->canShowName()) {
            return ['generations' => 0, 'individuals' => 0, 'families' => 0];
        }

        $generations = 1;
        $individuals = 1;
        $families    = [];

        $level = [$founder];
        $seen  = [$founder->xref() => true];

        while ($level !== [] && $generations < 40 && $individuals < self::MAX_PEOPLE_PER_SERIES) {
            $next = [];

            foreach ($level as $person) {
                if (!$person->canShow() || !$person->canShowName()) {
                    continue;
                }

                foreach ($person->spouseFamilies() as $family) {
                    if (!$family->canShow() || !$family->canShowName()) {
                        continue;
                    }

                    $families[$family->xref()] = true;

                    foreach ($family->children() as $child) {
                        if (!$child instanceof Individual || !$child->canShow() || !$child->canShowName() || isset($seen[$child->xref()])) {
                            continue;
                        }

                        $seen[$child->xref()] = true;
                        $next[]               = $child;
                        $individuals++;
                    }
                }
            }

            if ($next === []) {
                break;
            }

            $generations++;
            $level = $next;
        }

        return [
            'generations' => $generations,
            'individuals' => $individuals,
            'families'    => count($families),
        ];
    }
}
