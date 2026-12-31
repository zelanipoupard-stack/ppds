# PPDS - Poupard Personal Data System

Module tout-en-un pour **webtrees 2.2.6** (PHP 8.3 ou supérieur).

> **Attention :** l’édition des coordonnées depuis l’annuaire modifie les faits GEDCOM d’une personne via les mécanismes de changements en attente de webtrees. Faites une sauvegarde de votre arbre avant de modifier des coordonnées.

## Téléchargement

**Version actuelle : 1.0.0.**

Depuis le dépôt GitHub, utilisez **Code → Download ZIP**, puis extrayez l’archive. Le dossier à installer est `ppds/`.

## Fonctionnalités

- **Thème intégré :** PPDS est aussi un thème webtrees, avec plusieurs palettes pour le site public, réglables depuis l’administration PPDS ; aucun thème tiers n’est requis.
- **Bandeau du site :** image téléversée depuis l’administration et affichée en tête des pages.
- **Accueil enrichi :** carte de dispersion géographique, nuage de noms cliquable, marquage Sosa, fiche personnalisée du visiteur et éventail des ancêtres imprimable.
- **Pages de lignée :** pages Ancêtres et Descendants imprimables, avec étoiles de branche et lignée Sosa colorée.
- **Fiche individu :** onglet « Lignée » et barre latérale « Numérotation Sosa » pour les membres connectés.
- **Renseignements manquants :** contrôle des données manquantes de l’arbre.
- **Annuaire des coordonnées des vivants :** une ligne par personne ou par couple, avec liste des vivants à relancer. L’édition des coordonnées est réservée aux personnes autorisées par webtrees ; les autres membres ont un accès en lecture seule.
- **Pages guidées :** pages HTML en nombre illimité, placées dans le menu PPDS, le menu horizontal, le pied de page ou accessibles par lien direct. Visibilité : tous, visiteurs, membres ou administrateurs.
- **CSS et JavaScript du site :** réglages par site, servis automatiquement par le module.

## Structure du module

- `module.php` : point d’entrée du module et méthodes compatibles avec webtrees.
- `includes/` : 23 traits thématiques utilisés par le module.
- `resources/css/` : feuilles de style.
- `resources/js/` : scripts JavaScript.
- `resources/views/` : vues PHTML du module.
- `public/` : fichiers téléversés par l’administrateur, comme le bandeau, le favicon et la musique. Ce dossier est créé au besoin ; ne le supprimez pas lors d’une mise à jour.

## Prérequis

- **webtrees 2.2.6** et **PHP 8.3 ou supérieur**.
- **Aucune dépendance Composer :** le module est autonome.
- **Éventail des ancêtres :** utilise le module `webtrees-fan-chart` s’il est installé ; sans lui, cette fonctionnalité est masquée.
- **Statistiques enrichies :** le lien vers les statistiques est configurable dans les préférences PPDS et n’est pas indispensable au fonctionnement de base.
- **Carte :** Leaflet est chargé depuis `unpkg.com` et les tuiles proviennent d’OpenStreetMap ; une connexion à ces services est nécessaire pour afficher la carte.

## Installation

1. Sauvegardez votre arbre et vos fichiers webtrees.
2. Téléchargez et extrayez le module PPDS.
3. Copiez le dossier `ppds/` dans `modules_v4/`.
4. Vérifiez que `module.php`, `includes/` et `resources/` sont bien copiés avec le dossier.
5. Dans webtrees, allez dans **Administration → Tous les modules** et activez **PPDS**.
6. Videz le cache webtrees.
7. Si vous souhaitez utiliser PPDS comme thème, sélectionnez-le comme thème du site.
8. Ouvrez les préférences PPDS pour configurer les pages guidées, le courrier de contact, le bandeau, les CSS/JavaScript du site et le bloc d’accueil.

## Mise à jour

1. Sauvegardez votre arbre et conservez une copie du dossier `public/` du module.
2. Téléchargez la nouvelle version de PPDS.
3. Remplacez `module.php`, `includes/` et `resources/` par les nouveaux fichiers.
4. Ne supprimez pas `public/` : il contient les fichiers téléversés.
5. Videz le cache webtrees.
6. Vérifiez l’activation du module, l’annuaire, les pages guidées et la confidentialité avant de republier le site.

Les réglages du module sont enregistrés dans webtrees ; ils ne sont pas perdus lorsque les fichiers du module sont remplacés.

## Dépannage

- **Le module n’apparaît pas :** vérifiez que le dossier s’appelle `ppds/` et se trouve dans `modules_v4/`, que les fichiers PHP sont lisibles et que le cache webtrees a été vidé.
- **Erreur PHP ou page blanche :** vérifiez la version de webtrees et de PHP, puis consultez les logs de l’hébergeur. Restaurez la sauvegarde si nécessaire.
- **La carte reste vide :** vérifiez l’accès à `unpkg.com` et aux tuiles OpenStreetMap, ainsi que les bloqueurs de contenu du navigateur.
- **L’annuaire est vide :** vérifiez que des personnes vivantes sont visibles avec vos droits, qu’elles ont au moins 16 ans et que leurs coordonnées sont renseignées.
- **La modification des coordonnées est impossible :** votre compte doit avoir le droit de modifier la fiche webtrees correspondante. Les modifications passent par les changements en attente.
- **Le thème PPDS n’est pas appliqué :** sélectionnez-le dans les réglages du thème du site, puis videz le cache.

## Confidentialité

PPDS respecte les règles de confidentialité de webtrees : les personnes vivantes et privées ne sont pas exposées aux visiteurs non autorisés. Les pages guidées, l’annuaire et les outils sont filtrés selon les droits de l’utilisateur et la visibilité configurée.

## Licence et crédits

Module personnalisé, distribué tel quel, sans garantie.

La carte utilise **Leaflet** et **OpenStreetMap** ; leurs crédits sont affichés dans la carte.

Les évolutions sont listées dans [CHANGELOG.md](CHANGELOG.md).
