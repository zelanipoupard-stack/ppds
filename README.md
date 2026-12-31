# PPDS - Poupard Personal Data System

Module tout-en-un pour **webtrees 2.2.6** (PHP 8.3 ou supérieur).

> **Attention :** l’édition des coordonnées depuis l’annuaire modifie les faits GEDCOM d’une personne via les mécanismes de changements en attente de webtrees. Faites une sauvegarde de votre arbre avant de modifier des coordonnées.

## Fonctionnalités

- **Thème intégré :** PPDS est aussi un thème webtrees, avec une palette Sepia ; aucun thème tiers n’est requis.
- **Bandeau du site :** image téléversée depuis l’administration et affichée en tête des pages.
- **Accueil enrichi :** carte de dispersion géographique, nuage de noms cliquable, marquage Sosa, fiche personnalisée du visiteur et éventail des ancêtres imprimable.
- **Pages de lignée :** pages Ancêtres et Descendants imprimables, avec étoiles de branche et lignée Sosa colorée.
- **Fiche individu :** onglet « Lignée » et barre latérale « Numérotation Sosa » pour les membres connectés.
- **Renseignements manquants :** contrôle des données manquantes de l’arbre.
- **Annuaire des coordonnées des vivants :** une ligne par personne ou par couple, avec liste des vivants à relancer. L’édition des coordonnées est réservée aux personnes autorisées par webtrees ; les autres membres ont un accès en lecture seule.
- **Pages guidées :** pages HTML en nombre illimité, placées dans le menu PPDS, le menu horizontal, le pied de page ou accessibles par lien direct. Visibilité : tous, visiteurs, membres ou administrateurs.
- **CSS et JavaScript du site :** réglages par site, servis automatiquement par le module.

## Installation

1. Copiez le dossier `ppds/` dans `modules_v4/`.
2. Vérifiez que les dossiers `includes/` et `resources/` sont copiés avec `module.php`.
3. Dans webtrees, allez dans **Administration → Tous les modules** et activez **PPDS**.
4. Videz le cache webtrees.
5. Si vous souhaitez utiliser PPDS comme thème, sélectionnez-le comme thème du site.
6. Ouvrez les préférences PPDS pour configurer les pages guidées, le courrier de contact, le bandeau, les CSS/JavaScript du site et le bloc d’accueil.

## Structure du module

- `module.php` : point d’entrée du module et méthodes compatibles avec webtrees.
- `includes/` : 23 traits thématiques utilisés par le module.
- `resources/css/` : feuilles de style.
- `resources/js/` : scripts JavaScript.
- `resources/views/` : vues PHTML du module.

## Prérequis

- **webtrees 2.2.6** et **PHP 8.3 ou supérieur**.
- **Aucune dépendance Composer :** le module est autonome.
- **Éventail des ancêtres :** utilise le module `webtrees-fan-chart` s’il est installé ; sans lui, cette fonctionnalité est masquée.
- **Statistiques enrichies :** le lien vers les statistiques est configurable dans les préférences PPDS et n’est pas indispensable au fonctionnement de base.

## Confidentialité

PPDS respecte les règles de confidentialité de webtrees : les personnes vivantes et privées ne sont pas exposées aux visiteurs non autorisés. Les pages guidées, l’annuaire et les outils sont filtrés selon les droits de l’utilisateur et la visibilité configurée.

## Licence et crédits

Module personnalisé, distribué tel quel, sans garantie.
