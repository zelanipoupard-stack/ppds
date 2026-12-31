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

trait PpdsChartsTrait
{
    /* ---- Éventail des ancêtres (module webtrees-fan-chart) ---- */

    private function fanChartScript(Tree $tree): string
    {
        // L'éventail suit le choix du visiteur s'il a sélectionné sa fiche,
        // sinon l'individu racine de l'arbre (comportement historique).
        $root = $this->resolveRoot($tree)['person'];

        $xref_visiteur = $this->visitorXref($tree);

        if ($xref_visiteur !== null) {
            $choisi = Registry::individualFactory()->make($xref_visiteur, $tree);

            if ($choisi instanceof Individual && $choisi->canShow()) {
                $root = $choisi;
            }
        }

        if ($root === null) {
            return '';
        }

        try {
            $module = Registry::container()->get(ModuleService::class)->findByName('_webtrees-fan-chart_');

            if ($module === null || !method_exists($module, 'chartUrl')) {
                return '';
            }

            $url = $module->chartUrl($root);

            // L'éventail est affiché en entier pour tous : on force le nombre
            // de générations dans l'URL. Si chartUrl contient déjà un
            // paramètre « generations » (réglage du module éventail), on le
            // REMPLACE (un doublon serait ignoré au profit du premier).
            if (preg_match('/([?&])generations=\d+/', $url)) {
                $url = preg_replace('/([?&])generations=\d+/', '${1}generations=' . self::GENERATIONS, $url);
            } else {
                $url .= (str_contains($url, '?') ? '&' : '?') . 'generations=' . self::GENERATIONS;
            }
        } catch (\Throwable) {
            return '';
        }

        $json     = (string) json_encode($url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $can_json = Auth::check() ? 'true' : 'false';

        $script = <<<'JS'
(function () {
  var URL_FAN = __URL__;
  var CAN_PRINT = __CAN_PRINT__;

  function purge(frame) {
    try {
      var doc = frame.contentDocument || frame.contentWindow.document;
      if (doc.getElementById('ppds-fan-css')) { return; }
      if (!doc.querySelector('svg,.wt-fan-chart,.fan-chart')) { setTimeout(function () { purge(frame); }, 500); return; }
      var st = doc.createElement('style');
      st.id = 'ppds-fan-css';
      st.textContent =
        'header,nav,footer,.wt-footer-container,.wt-breadcrumbs,.navbar,form,.wt-page-title,.btn,.btn-group,.form-select,.wt-chart-options,.wt-fan-chart-controls{display:none!important;}' +
        'body{margin:0!important;padding:0!important;overflow:auto!important;background:transparent!important;}' +
        '.container,.wt-main-container,.wt-main-content{max-width:100%!important;padding:0!important;margin:0!important;}' +
        '.wt-fan-chart,.fan-chart{width:100%!important;height:auto!important;margin:0 auto!important;}' +
        'svg{width:100%!important;height:auto!important;display:block;margin:0 auto!important;}' +
        '#inner-content,.wt-main-content{text-align:center!important;}';
      doc.head.appendChild(st);
    } catch (e) { setTimeout(function () { purge(frame); }, 500); }
  }

  function inject() {
    if (document.getElementById('ppds-fan-wrap')) { return; }

    // Tout en bas de la page, hors de la boîte du bloc, juste avant le pied de page.
    var host = document.getElementById('content') || document.querySelector('main');
    if (!host) { return; }

    // Pleine largeur de la fenêtre, sans la barre de défilement (évite le débordement horizontal).
    var box = document.createElement('div');
    box.id = 'ppds-fan-wrap';
    box.style.cssText = 'position:relative;left:50%;transform:translateX(-50%);clear:both;margin-top:2rem;background:transparent;border:0;padding:0;box-sizing:border-box;max-width:100vw;';
    function fit() { box.style.width = document.documentElement.clientWidth + 'px'; }
    fit();
    window.addEventListener('resize', fit);

    var frame = document.createElement('iframe');
    frame.src = URL_FAN;
    frame.title = '\u00c9ventail des anc\u00eatres';
    frame.style.cssText = 'width:100%;max-width:100%;height:1300px;border:0;display:block;margin:0 auto;background:transparent;';
    frame.addEventListener('load', function () { purge(frame); });

    box.appendChild(frame);

    if (CAN_PRINT) {
      // Bouton sous l'éventail : extrait le SVG/PNG du graphique (même origine)
      // et l'imprime seul dans une nouvelle fenêtre, en paysage.
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'btn btn-sm btn-outline-secondary ppds-fan-print ppds-noprint';
      btn.style.cssText = 'display:block;margin:10px auto 0;';
      btn.textContent = '\ud83d\udda8\ufe0f Imprimer l\u2019\u00e9ventail (paysage)';
      btn.addEventListener('click', function () {
        var doc = frame.contentDocument;
        var win = frame.contentWindow;

        // La fenêtre d'impression est ouverte IMMÉDIATEMENT (geste utilisateur,
        // donc anti-popup OK), puis remplie quand l'image est prête.
        var w = window.open('', '_blank');
        if (!w) { window.open(URL_FAN, '_blank', 'noopener'); return; }

        function fallback() {
          try { w.close(); } catch (e) {}
          window.open(URL_FAN, '_blank', 'noopener');
        }

        try {
          if (!doc || !win) { fallback(); return; }

          // 1) Intercepter l'image que l'export natif du module va produire.
          var captured = { url: null, type: '' };
          var origCreate = win.URL.createObjectURL.bind(win.URL);
          win.URL.createObjectURL = function (blob) {
            var u = origCreate(blob);
            if (u && blob && /png|jpeg|image|svg/.test(blob.type || '')) {
              captured.url = u;
              captured.type = blob.type || '';
            }
            return u;
          };
          try {
            var origAnchorClick = win.HTMLAnchorElement.prototype.click;
            win.HTMLAnchorElement.prototype.click = function () {
              var h = this.getAttribute('href') || '';
              if (/^(blob:|data:image)/.test(h)) {
                captured.url = h;
                captured.type = h.slice(0, 40);
                // L'image est capturée pour l'impression : pas de téléchargement.
                return undefined;
              }
              return origAnchorClick.apply(this, arguments);
            };
          } catch (e) {}
          try {
            // Interception de l'affectation directe « a.href = ... ».
            var hrefDesc = Object.getOwnPropertyDescriptor(win.HTMLAnchorElement.prototype, 'href');
            if (hrefDesc && hrefDesc.set) {
              Object.defineProperty(win.HTMLAnchorElement.prototype, 'href', {
                set: function (v) {
                  if (/^(blob:|data:image)/.test(v || '')) {
                    captured.url = v;
                    captured.type = (v || '').slice(0, 40);
                  }
                  return hrefDesc.set.call(this, v);
                },
                get: function () { return hrefDesc.get.call(this); }
              });
            }
          } catch (e) {}
          try {
            // Interception de setAttribute('href', ...) sur les liens.
            var origSetAttr = win.Element.prototype.setAttribute;
            win.Element.prototype.setAttribute = function (name, value) {
              try {
                var tag = (this.tagName || '').toLowerCase();
                if (tag === 'a' && (name || '').toLowerCase() === 'href' && /^(blob:|data:image)/.test(value || '')) {
                  captured.url = value;
                  captured.type = (value || '').slice(0, 40);
                }
              } catch (e2) {}
              return origSetAttr.apply(this, arguments);
            };
          } catch (e) {}

          // 2) Déclencher l'export PNG natif.
          var clicked = 0;
          var exportBtn = doc.getElementById('exportPNG') || doc.getElementById('exportSVG');
          if (exportBtn) {
            exportBtn.click();
            clicked++;
          }

          // 3) Imprimer automatiquement l'image produite.
          setTimeout(function () {
            win.URL.createObjectURL = origCreate;

            if (!captured.url) { fallback(); return; }

            var banner = '<img src="' + window.location.origin + '/header.png"'
              + ' style="display:block;margin:0 auto 3mm;max-width:100%;max-height:12vh;"'
              + ' onerror="this.remove()">';

            var d = w.document;
            d.open();
            d.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + document.title + '</title>'
              + '<style>'
              + '@page{size:A4 landscape;margin:3mm;}'
              + 'html,body{margin:0;padding:0;background:#fff;}'
              + 'img{display:block;margin:0 auto;max-width:100%;}'
              + '#ppds-img{width:100%;height:auto;max-height:none;}'
              + '</style></head><body>'
              + banner
              + '<img id="ppds-img" src="' + captured.url + '" alt="">'
              + '</body></html>');
            d.close();

            var printed = false;
            function doPrint() {
              if (printed) { return; }
              printed = true;
              try { w.focus(); w.print(); } catch (e) {}
            }

            var probe = new Image();
            probe.onload = function () {
              var finalUrl = captured.url;

              try {
                var c = document.createElement('canvas');
                c.width = probe.naturalWidth;
                c.height = probe.naturalHeight;

                var ctx = c.getContext('2d');
                ctx.drawImage(probe, 0, 0);

                var data = ctx.getImageData(0, 0, c.width, c.height).data;
                var W = c.width, H = c.height;
                var minX = W, minY = H, maxX = -1, maxY = -1;

                for (var y = 0; y < H; y++) {
                  for (var x = 0; x < W; x++) {
                    var i = (y * W + x) * 4;
                    if (data[i + 3] > 10 && !(data[i] > 248 && data[i + 1] > 248 && data[i + 2] > 248)) {
                      if (x < minX) { minX = x; }
                      if (x > maxX) { maxX = x; }
                      if (y < minY) { minY = y; }
                      if (y > maxY) { maxY = y; }
                    }
                  }
                }

                if (maxX > minX && maxY > minY) {
                  var pad = 10;
                  var sx  = Math.max(0, minX - pad);
                  var sy  = Math.max(0, minY - pad);
                  var cw  = Math.min(W - sx, maxX - minX + pad * 2);
                  var ch  = Math.min(H - sy, maxY - minY + pad * 2);

                  var c2 = document.createElement('canvas');
                  c2.width = cw;
                  c2.height = ch;
                  c2.getContext('2d').drawImage(probe, sx, sy, cw, ch, 0, 0, cw, ch);
                  finalUrl = c2.toDataURL('image/png');
                }
              } catch (et) {
              }

              var img = d.getElementById('ppds-img');
              if (img) {
                img.onload = function () { setTimeout(doPrint, 250); };
                img.onerror = fallback;
                img.src = finalUrl;
              } else {
                fallback();
              }
            };
            probe.onerror = fallback;
            probe.src = captured.url;

            setTimeout(doPrint, 8000);
          }, 1500);
        } catch (e) {
          fallback();
        }
      });
      box.appendChild(btn);
    }

    host.appendChild(box);
    purge(frame);
  }

  function start() {
    inject();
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

        return '<script>' . str_replace(['__URL__', '__CAN_PRINT__'], [$json, $can_json], $script) . '</script>';
    }

    /**
     * Les ancêtres Sosa 2 à 15 de la racine, repérés par leur nom dans le
     * bloc d'accueil (.accueil), sont précédés d'une étoile colorée.
     *
     * Racine = individu par défaut de l'arbre (comme la carte et les lignées).
     */
    private function sosaMarkerScript(Tree $tree): string
    {
        $root = $this->resolveRoot($tree)['person'];

        if ($root === null) {
            return '';
        }

        $ancestors = $this->sosaAncestors($root, 4)['people'];
        $map       = [];

        foreach (self::SOSA_STAR_COLORS as $number => $color) {
            if (!isset($ancestors[$number]) || !$ancestors[$number]->canShowName()) {
                continue;
            }

            // Nom en texte brut, sans balises,
            // avec une espace entre les balises collées.
            $name = strip_tags((string) preg_replace('/></', '> <', $ancestors[$number]->fullName()));
            $name = str_replace('++', '', $name);
            $name = trim((string) preg_replace('/\s+/', ' ', html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

            if ($name !== '') {
                $map[$name] = ['s' => $number, 'c' => $color];
            }
        }

        if ($map === []) {
            return '';
        }

        $json = (string) json_encode($map, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $script = <<<'JS'
(function () {
  var MAP = __MAP__;
  var names = Object.keys(MAP).sort(function (a, b) { return b.length - a.length; });
  if (!names.length) { return; }
  var escaped = names.map(function (n) { return n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); });
  var re = new RegExp('(' + escaped.join('|') + ')', 'g');

  function mark() {
    var root = document.querySelector('.accueil');
    if (!root) { return; }
    var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
      acceptNode: function (n) {
        if (!n.nodeValue || !n.nodeValue.trim()) { return NodeFilter.FILTER_REJECT; }
        var p = n.parentNode;
        if (!p || p.nodeName === 'SCRIPT' || p.nodeName === 'STYLE') { return NodeFilter.FILTER_REJECT; }
        if (p.closest && p.closest('.cb-sosa')) { return NodeFilter.FILTER_REJECT; }
        return NodeFilter.FILTER_ACCEPT;
      }
    });
    var nodes = [];
    while (walker.nextNode()) { nodes.push(walker.currentNode); }
    nodes.forEach(function (n) {
      var text = n.nodeValue;
      re.lastIndex = 0;
      if (!re.test(text)) { return; }
      re.lastIndex = 0;
      var frag = document.createDocumentFragment();
      var last = 0, m;
      while ((m = re.exec(text)) !== null) {
        if (m.index > last) { frag.appendChild(document.createTextNode(text.slice(last, m.index))); }
        var info = MAP[m[1]];
        var span = document.createElement('span');
        span.className = 'cb-sosa';
        span.setAttribute('data-sosa', info.s);
        span.title = 'Sosa ' + info.s;
        span.style.color = info.c;
        span.textContent = '\u2605 ' + m[1];
        frag.appendChild(span);
        last = m.index + m[1].length;
      }
      if (last < text.length) { frag.appendChild(document.createTextNode(text.slice(last))); }
      n.parentNode.replaceChild(frag, n);
    });
  }

  function start() {
    mark();
    // Le contenu de l'accueil peut arriver après (injections d'autres modules) :
    // on surveille quelques secondes, puis on arrête.
    var observer = new MutationObserver(mark);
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

        return '<script>' . str_replace('__MAP__', $json, $script) . '</script>';
    }

    /**
     * Bouton « Imprimer » (membres connectés) : n'imprime QUE la lignée,
     * dans un document isolé, pas le reste de la fiche ou de la page.
     */
    private function printButton(): string
    {
        $css = (string) json_encode(self::PRINT_CSS, JSON_UNESCAPED_UNICODE);

        $js = "(function(b){var a=b.closest('.ppds-lignee');if(!a){window.print();return;}"
            . "var c=a.cloneNode(true);c.querySelectorAll('.ppds-noprint').forEach(function(n){n.remove();});"
            . "var f=document.createElement('iframe');f.style.cssText='position:fixed;right:0;bottom:0;width:0;height:0;border:0;';"
            . "document.body.appendChild(f);var d=f.contentWindow.document;d.open();"
            . "d.write('<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>'+document.title+'</title><style>'+" . $css . "+'</style></head><body>'+c.innerHTML+'</body></html>');"
            . "d.close();setTimeout(function(){f.contentWindow.focus();f.contentWindow.print();"
            . "setTimeout(function(){f.remove();},1500);},250);})(this)";

        return '<button type="button" class="btn btn-sm btn-primary ppds-noprint" onclick="' . e($js) . '">🖨️ Imprimer</button>';
    }
}
