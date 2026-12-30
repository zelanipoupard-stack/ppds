/* =====================================================================
   PPDS — reconstruction des infobulles « ? » (à placer dans
   modules_v4/ppds/resources/js/ppds-accueil.js)
   Servi par le module via la route ppds-js.
   ===================================================================== */

/* ===== Reconstruction des infobulles "?" (immédiate, avant affichage) ===== */
(function () {
  var zone = document.querySelector('.wt-main-content') || document.body;

  function construir() {
    document.querySelectorAll('sup.pt-infobulle').forEach(function (sup) {
      if (sup.querySelector('.bulle-txt')) return; // déjà fait
      var texte = sup.textContent.replace(/^\s*\?/, '');
      sup.textContent = '?';
      var bulle = document.createElement('span');
      bulle.className = 'bulle-txt';
      bulle.textContent = texte;
      sup.appendChild(bulle);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', construir);
  } else {
    construir();
  }
})();