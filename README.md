# PPDS - Poupard Personal Data System

Module tout-en-un pour **webtrees 2.2.9** (PHP 8.3 ou supérieur).

> **Conçu pour les pages perso Free :** PPDS est développé principalement pour un site webtrees hébergé sur les pages personnelles Free. L’hébergement partagé peut limiter le CPU, la mémoire, le temps d’exécution PHP et les droits d’écriture ; ces limites dépendent du compte et de l’offre Free.

> **Attention :** l’édition des coordonnées depuis l’annuaire modifie les faits GEDCOM d’une personne via les mécanismes de changements en attente de webtrees. Faites une sauvegarde de votre arbre avant de modifier des coordonnées.

## Téléchargement

**Version actuelle : 1.0.0.**

Depuis le dépôt GitHub, utilisez **Code → Download ZIP**, puis extrayez l’archive. Le dossier à installer est `ppds/`.

## Fonctionnalités

- **Thème public personnalisable :** PPDS est aussi un thème webtrees, sans thème tiers requis. La page privée **Apparence du site** propose 10 choix : Sepia, Clair, Sombre, Café au lait, Bleu sarcelle, Lagon bleu, Sage, Chocolat belge, Nocturne et Personnalisé. Elle comprend un aperçu, les descriptions, le contrôle de contraste, la comparaison avant/après, les codes hexadécimaux, la duplication des couleurs et un lien vers le site public. Sepia reste le choix par défaut et l’administration n’est pas modifiée.
- **Navigateur familial configurable :** une option privée, désactivée par défaut, place les familles parentes et les parents par alliance en dernier sur toutes les fiches des personnes du site. Les familles du/de la conjoint(e) et les enfants par alliance sont affichés en premier ; l’ordre natif de webtrees est conservé tant que l’option est désactivée.
- **Carte de dispersion enrichie :** choix public « Ancêtres Sosa », « Descendants des branches » ou « Les deux », filtre par couleur dans la légende et bouton « Tous ». Les cercles grandissent avec le nombre d’événements et les points proches sont regroupés dans chaque série. Les groupes sont sombres avec un nombre blanc et un liseré de la couleur de la série ; les points simples restent colorés sans numéro.
- **Aide et plein écran de la carte :** bouton « ? » avec explication, popup ouverte vers la gauche et bouton « Plein écran » visible qui conserve le mode et le filtre dans la nouvelle fenêtre.
- **Confidentialité de la carte :** pour les visiteurs non connectés, les personnes vivantes sont masquées et les liens sont retirés ; les personnes et lieux publics restent affichés sans liens. Les membres connectés conservent le comportement normal de webtrees.
- **Annuaire des coordonnées des vivants :** trois modes (individu, couple et vivants sans coordonnées), dates de naissance, badges de toutes les branches Sosa, tri par nom puis prénom et affichage au format « NOM Prénom ». L’édition reste réservée aux personnes autorisées par webtrees ; les autres membres ont un accès en lecture seule.
- **Accueil et statistiques :** nuage de noms cliquable, marquage Sosa, fiche personnalisée du visiteur, éventail des ancêtres imprimable et compteur global de générations. Les statistiques et les liens sont filtrés selon les droits ; les visiteurs ne voient que les compteurs publics autorisés.
- **Statistiques et santé de l’arbre :** page configurable avec huit onglets publics (démographie et longévité, famille et structure, géographie, temps et calendrier, noms et prénoms, métiers et vie quotidienne, clins d’œil historiques et visuels, santé et qualité), un bandeau de synthèse et des notes explicatives dans des popups. L’onglet Famille présente la table Sosa agrégée de la racine par défaut : fiches visibles et positions théoriques, totaux cumulés, moyenne des années de naissance et libellés des ancêtres. Les graphiques légers en CSS et les seuils de cinq cas pour les nouveaux indicateurs rendent les résultats plus lisibles. Les réglages privés choisissent les indicateurs et leur visibilité ; les identités individuelles ne sont pas exposées publiquement. Six lots supplémentaires sont configurables séparément : records familiaux, records de noms et prénoms, mobilité et distances, calendrier et curiosités, structure et implexe, actes, dates et témoins. Ils sont masqués par défaut pour les visiteurs et n’exposent que des agrégats publics. Le premier lot ajoute le record de veuvage, la distance GPS maximale entre époux, l’année record, les mois calmes, les familles de trois enfants, les trois siècles, le cumul des vies d’une fratrie et les professions. Le deuxième lot ajoute les fossés et intervalles entre générations, les fratries en miroir, la répartition des sexes par branche, les âges au décès fréquents ou ronds, les prénoms rares par siècle, partagés entre générations, palindromes et anagrammes, les communes visitées, les distances GPS parent-enfant, les jours de semaine par siècle, le score de survie configurable et les dates sans naissance. Les extensions techniques optionnelles couvrent CHR/BAPM, les remariages, les prénoms alternatifs et surnoms, les médias, les témoins non familiaux et les officiers d’état civil. Une feuille de route repliable recense aussi les indicateurs qui nécessitent de nouvelles données ou sources. Le réglage « Indicateurs avancés » regroupe les calculs complémentaires et signale explicitement les données ou sources manquantes. Les calculs sont mis en cache pour accélérer la navigation entre les onglets.
- **Bandeau du site :** image téléversée depuis l’administration et affichée en tête des pages.
- **Pages de lignée :** pages Ancêtres et Descendants imprimables, avec étoiles de branche et lignée Sosa colorée.
- **Fiche individu :** onglet « Lignée » et barre latérale « Numérotation Sosa » pour les membres connectés.
- **Renseignements manquants :** contrôle des données manquantes de l’arbre, avec lectures optimisées.
- **Pages guidées et administration :** pages HTML en nombre illimité, placées dans le menu PPDS, le menu horizontal, le pied de page ou accessibles par lien direct, avec visibilité pour tous, visiteurs, membres ou administrateurs. Les écrans « Pages guidées » et « Réglages du site » sont séparés et disposent d’un fil d’Ariane ; les réglages couvrent le contact, les statistiques, le bandeau, le favicon, la musique, le CSS/JavaScript et le bloc d’accueil.
- **Masquage visuel pour les visiteurs :** réglages privés désactivés par défaut pour les faits de parenté, la case des parents et la recherche d’en-tête. Le CSS n’est injecté que pour les visiteurs non connectés ; il s’agit d’un masquage visuel, pas d’une protection côté serveur.

## Structure du module

- `module.php` : point d’entrée du module et méthodes compatibles avec webtrees.
- `includes/` : 24 traits thématiques utilisés par le module.
- `resources/css/` : feuilles de style.
- `resources/js/` : scripts JavaScript.
- `resources/views/` : vues PHTML du module.
- `public/` : fichiers téléversés par l’administrateur, comme le bandeau, le favicon et la musique. Ce dossier est créé au besoin ; ne le supprimez pas lors d’une mise à jour.

## Prérequis

- **webtrees 2.2.9** et **PHP 8.3 ou supérieur**.
- **Aucune dépendance Composer :** le module est autonome.
- **Pages perso Free :** le module ne repose ni sur cron, ni sur shell, ni sur l’installation de paquets système. Les ressources partagées peuvent imposer de réduire les calculs, notamment les statistiques sur un grand arbre.
- **Navigateur familial :** l’option d’ordre personnalisé utilise le module natif « Family navigator » de webtrees ; il doit être activé.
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
8. Ouvrez les préférences PPDS pour configurer les pages guidées et les réglages du site, puis la page **Apparence du site** pour le thème public. Les options de masquage visuel et de navigateur familial sont dans **Réglages du site**.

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
- **Page lente ou erreur de temps d’exécution :** sur Free, désactivez les indicateurs statistiques non nécessaires et testez sur une copie de l’arbre. Vérifiez aussi les limites de votre compte auprès de l’hébergeur.
- **Téléversement impossible :** vérifiez que le dossier `public/` peut être écrit par webtrees ; les permissions disponibles dépendent de l’offre Free.
- **La carte reste vide :** vérifiez l’accès à `unpkg.com` et aux tuiles OpenStreetMap, ainsi que les bloqueurs de contenu du navigateur.
- **L’annuaire est vide :** vérifiez que des personnes vivantes sont visibles avec vos droits, qu’elles ont au moins 16 ans et que leurs coordonnées sont renseignées.
- **La modification des coordonnées est impossible :** votre compte doit avoir le droit de modifier la fiche webtrees correspondante. Les modifications passent par les changements en attente.
- **L’ordre des familles ne change pas :** activez l’option correspondante dans **Réglages du site**, vérifiez que le module natif « Family navigator » est activé, puis videz le cache webtrees.
- **La palette publique ne change pas :** ouvrez **Apparence du site**, choisissez une palette ou personnalisez les couleurs, enregistrez, puis videz le cache.
- **Le thème PPDS n’est pas appliqué :** sélectionnez-le dans les réglages du thème du site, puis videz le cache.

## Confidentialité

PPDS respecte les règles de confidentialité de webtrees : les personnes vivantes et privées ne sont pas exposées aux visiteurs non autorisés. Les pages guidées, l’annuaire et les outils sont filtrés selon les droits de l’utilisateur et la visibilité configurée.

Sur la carte publique, les visiteurs non connectés ne voient pas les personnes vivantes et ne reçoivent pas de liens vers les fiches ; les membres connectés conservent le comportement normal. Le masquage visuel optionnel ne remplace pas ces droits webtrees et ne protège pas les données côté serveur.

## Licence et crédits

Module personnalisé, distribué tel quel, sans garantie.

La carte utilise **Leaflet** et **OpenStreetMap** ; leurs crédits sont affichés dans la carte.
