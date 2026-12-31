<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Http\Exceptions\HttpAccessDeniedException;
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\Http\RequestHandlers\LoginPage;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Site;
use Fisharebest\Webtrees\Tree;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\ServerRequestInterface;

trait PpdsPagesAdminTrait
{
    /* ---------------------------------------------------------------------
     * PAGE « PPDS — Préférences » (Administration → Tous les modules)
     * Présentation du module + liens vers les pages guidées et les réglages du site.
     * ------------------------------------------------------------------ */

    /**
     * Affichage de la page de préférences (admin seulement).
     */
    public function getAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        // Diagnostic temporaire : visible uniquement dans la page de
        // configuration administrateur. Il permet de contrôler le contexte
        // réel du contrôleur frontal et les erreurs d'enregistrement des routes.
        $boot_error = '';
        try {
            $stored_boot_error = DB::table('module_setting')
                ->where('module_name', $this->name())
                ->where('setting_name', self::BOOT_ERROR_SETTING)
                ->value('setting_value');
            $boot_error = is_string($stored_boot_error) ? $stored_boot_error : '';
        } catch (\Throwable $exception) {
            $boot_error = 'Lecture du diagnostic impossible : ' . $exception->getMessage();
        }

        $pages_admin_url = $this->ppdsUrl(self::ROUTE_PAGES_URL, ['tree' => $tree->name()]);
        $settings_url = $this->ppdsUrl(self::PPDS_ROUTE_SETTINGS_URL, ['tree' => $tree->name()]);
        $appearance_url = $this->ppdsUrl(self::PPDS_ROUTE_APPEARANCE_URL, ['tree' => $tree->name()]);

        $this->layout = 'layouts/administration';

        return $this->viewResponse($this->name() . '::config', [
            'title'                  => $this->title(),
            'module_name'            => $this->name(),
            'tree'                   => $tree,
            'pages_admin_url'        => $pages_admin_url,
            'settings_url'           => $settings_url,
            'appearance_url'         => $appearance_url,
            'ppds_diag_script_name'  => (string) ($_SERVER['SCRIPT_NAME'] ?? '(non défini)'),
            'ppds_diag_base_path'    => $this->webtreesBasePath(),
            'ppds_diag_route'        => self::ROUTE_PAGES_URL,
            'ppds_diag_boot_error'   => $boot_error,
        ]);
    }

    /**
     * Aucun réglage global à enregistrer : retour à la liste des pages guidées.
     */
    public function postAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        return redirect($this->ppdsUrl(self::ROUTE_PAGES_URL, ['tree' => $tree->name()]));
    }

    /**
     * La page est-elle visible pour le visiteur courant ?
     * all = tous ; members = membres connectés ; admin = administrateur.
     */
   private function pageVisible(array $page): bool
{
    $visibility = $page['visibility'] ?? 'all';

    // Visiteurs non connectés uniquement
    if ($visibility === 'visitors') {
        return !Auth::check();
    }

    // Membres connectés uniquement
    if ($visibility === 'members') {
        return Auth::check();
    }

    // Administrateurs uniquement
    if ($visibility === 'admin') {
        return Auth::isAdmin();
    }

    // Tous les utilisateurs
    return true;
}

    /** Supprime (vide) les préférences d'une page. */
    private function deletePagePrefs(int $i): void
    {
        $this->resetPagesListCache();

        foreach (['menu', 'title', 'body', 'placement', 'visibility'] as $suffix) {
            $this->setPreference(self::PREF_PAGE . $i . '_' . $suffix, '');
        }
    }

    /**
     * Affichage d'une page guidée : /ppds-page/{p}.
     */
    private function pageShow(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        $p     = (int) $request->getAttribute('p');
        $pages = $this->pagesList();

        if (!isset($pages[$p])) {
            throw new HttpNotFoundException('Cette page guidée n’existe pas ou a été supprimée.');
        }

        $page = $pages[$p];

        if (!$this->pageVisible($page)) {
            if (!Auth::check()) {
                return redirect(route(LoginPage::class, [
                    'tree' => $tree->name(),
                    'url'  => (string) $request->getUri(),
                ]));
            }

            throw new HttpAccessDeniedException('Cette page n’est pas accessible avec ce compte.');
        }

        $this->layout = 'layouts/default';

        return $this->viewResponse($this->name() . '::guide-page', [
            'tree'       => $tree,
            'title'      => $page['title'],
            'page_title' => $page['title'],
            'page_body'  => $page['body'],
        ]);
    }

    private function appearanceAdminShow(ServerRequestInterface $request): ResponseInterface
    {
        if (!Auth::isAdmin()) {
            throw new HttpAccessDeniedException();
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        $palettes = $this->fwPalettes();
        $preview = [];

        foreach (array_keys($palettes) as $palette) {
            $preview[$palette] = $this->fwPreviewColors($palette);
        }

        $this->layout = 'layouts/administration';

        return $this->viewResponse($this->name() . '::appearance', [
            'title' => 'Apparence du site — PPDS',
            'tree' => $tree,
            'module_admin_url' => route('module', ['module' => $this->name(), 'action' => 'Admin']),
            'post_url' => $this->ppdsUrl(self::PPDS_ROUTE_APPEARANCE_URL, ['tree' => $tree->name()]),
            'public_url' => $this->frontControllerPrefix() . '%2Ftree%2F' . rawurlencode($tree->name()),
            'palettes' => $palettes,
            'palette' => $this->publicPalette(),
            'colors' => $this->publicColors(),
            'preview' => $preview,
        ]);
    }

    private function appearanceAdminSave(ServerRequestInterface $request): ResponseInterface
    {
        if (!Auth::isAdmin()) {
            throw new HttpAccessDeniedException();
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $url = $this->ppdsUrl(self::PPDS_ROUTE_APPEARANCE_URL, ['tree' => $tree->name()]);

        if (array_key_exists('reset', $body)) {
            $this->setPreference(self::PREF_PUBLIC_PALETTE, self::FW_PALETTE_DEFAULT);
            $this->setPreference(self::PREF_PUBLIC_COLORS, '');
            Site::setPreference('FA_DEFAULT_PALETTE', self::FW_PALETTE_DEFAULT);
            FlashMessages::addMessage('Le thème public a été réinitialisé en Sepia.', 'success');

            return redirect($url);
        }

        $palette = (string) ($body['palette'] ?? self::FW_PALETTE_DEFAULT);

        if (!isset($this->fwPalettes()[$palette])) {
            FlashMessages::addMessage('Palette inconnue : Sepia a été appliqué.', 'danger');
            $palette = self::FW_PALETTE_DEFAULT;
        }

        if ($palette === 'custom') {
            $colors = $this->publicColors();

            foreach (array_keys($colors) as $key) {
                $value = strtoupper((string) ($body['color_' . $key] ?? ''));

                if (preg_match('/^#[0-9A-F]{6}$/', $value) !== 1) {
                    FlashMessages::addMessage('Couleurs : chaque couleur doit être un code hexadécimal valide, par exemple #1d4ed8.', 'danger');

                    return redirect($url);
                }

                $colors[$key] = $value;
            }

            $this->setPreference(self::PREF_PUBLIC_COLORS, json_encode($colors, JSON_THROW_ON_ERROR));
        }

        $this->setPreference(self::PREF_PUBLIC_PALETTE, $palette);
        Site::setPreference('FA_DEFAULT_PALETTE', $palette);
        FlashMessages::addMessage('Le thème public a été enregistré.', 'success');

        return redirect($url);
    }

    /**
     * Administration des pages guidées et des réglages du site (admin seulement).
     */
    private function pagesAdminShow(ServerRequestInterface $request): ResponseInterface
    {
        if (!Auth::isAdmin()) {
            throw new HttpAccessDeniedException();
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        $target = $request->getUri()->getPath() . ' ' . (string) ($request->getQueryParams()['route'] ?? '');
        $settings_only = str_contains($target, '/ppds-site-settings');

        $pages = $this->pagesList();
        $next  = $pages === [] ? 1 : max(array_keys($pages)) + 1;

        // Édition d'UNE page (?edit=N ou ?edit=new) ou liste des pages.
        $edit      = $settings_only ? '' : (string) ($request->getQueryParams()['edit'] ?? '');
        $edit_page = null;

        if ($edit === 'new') {
            $edit_page = ['index' => $next, 'menu' => '', 'title' => '', 'placement' => 'menu', 'visibility' => 'all', 'body' => ''];
        } elseif ($edit !== '' && isset($pages[(int) $edit])) {
            $edit_page = $pages[(int) $edit];
            $edit      = (string) (int) $edit;
        } else {
            $edit = '';
        }

        $list_url = $this->ppdsUrl(self::ROUTE_PAGES_URL, ['tree' => $tree->name()]);
        $post_url = $settings_only
            ? $this->ppdsUrl(self::PPDS_ROUTE_SETTINGS_URL, ['tree' => $tree->name()])
            : $list_url;

        // Erreur éventuelle capturée au boot du module (routes/vues non
        // enregistrées) : affichée bien visible à l'administrateur.
        $boot_error = DB::table('module_setting')
            ->where('module_name', $this->name())
            ->where('setting_name', self::BOOT_ERROR_SETTING)
            ->value('setting_value');

        if (is_string($boot_error) && $boot_error !== '') {
            FlashMessages::addMessage('PPDS — erreur au démarrage du module (certaines routes ou vues ne sont pas enregistrées) : ' . $boot_error, 'danger');
        }

        $this->layout = 'layouts/administration';

        return $this->viewResponse($this->name() . '::' . ($settings_only ? 'settings' : 'pages'), [
            'title'         => $settings_only
                ? I18N::translate('Réglages du site') . ' — PPDS'
                : I18N::translate('Pages guidées') . ' — PPDS',
            'tree'          => $tree,
            'module_admin_url' => route('module', ['module' => $this->name(), 'action' => 'Admin']),
            'pages'         => $pages,
            'edit'          => $edit,
            'edit_page'     => $edit_page,
            'list_url'      => $list_url,
            'next'          => $next,
            'post_url'      => $post_url,
            'contact_email' => $this->contactEmail(),
            'stats_url'     => (string) $this->getPreference(self::PREF_STATS_URL, ''),
            'stats_label'   => (string) $this->getPreference(self::PREF_STATS_LABEL, 'Statistiques'),
            'banner_url'    => $this->bannerUrl(),
            'favicon_url'   => $this->faviconUrl(),
            'mp3_url'       => $this->mp3Url(),
            'visual_hide_enabled' => (string) $this->getPreference(self::PREF_VISUAL_HIDE_ENABLED, ''),
            'visual_hide_relation_facts' => (string) $this->getPreference(self::PREF_VISUAL_HIDE_RELATION_FACTS, ''),
            'visual_hide_show_relatives' => (string) $this->getPreference(self::PREF_VISUAL_HIDE_SHOW_RELATIVES, ''),
            'visual_hide_header_search' => (string) $this->getPreference(self::PREF_VISUAL_HIDE_HEADER_SEARCH, ''),
            'family_parents_last' => (string) $this->getPreference(self::PREF_FAMILY_PARENTS_LAST, ''),
            'statistics' => $this->ppdsStatisticsSettings(),
            'statistics_public_url' => $this->ppdsUrl(self::ROUTE_STATISTICS_URL, ['tree' => $tree->name()]),
        ]);
    }

    private function saveVisualHidingSettings(array $body): void
    {
        if (($body['privacy_settings'] ?? '') !== '1') {
            return;
        }

        $this->setPreference(self::PREF_VISUAL_HIDE_ENABLED, !empty($body['hide_relatives_enabled']) ? '1' : '');
        $this->setPreference(self::PREF_VISUAL_HIDE_RELATION_FACTS, !empty($body['hide_relation_facts']) ? '1' : '');
        $this->setPreference(self::PREF_VISUAL_HIDE_SHOW_RELATIVES, !empty($body['hide_show_relatives']) ? '1' : '');
        $this->setPreference(self::PREF_VISUAL_HIDE_HEADER_SEARCH, !empty($body['hide_header_search']) ? '1' : '');
    }

    private function saveFamilyNavigatorSettings(array $body): void
    {
        if (($body['family_nav_settings'] ?? '') !== '1') {
            return;
        }

        $this->setPreference(self::PREF_FAMILY_PARENTS_LAST, !empty($body['family_parents_last']) ? '1' : '');
    }

    /**
     * Enregistrement des pages guidées et des réglages du site (admin seulement).
     */
    private function pagesAdminSave(ServerRequestInterface $request): ResponseInterface
    {
        if (!Auth::isAdmin()) {
            throw new HttpAccessDeniedException();
        }

        $tree = $request->getAttribute('tree');

        if (!$tree instanceof Tree) {
            $tree = Registry::container()->get(\Fisharebest\Webtrees\Services\TreeService::class)->all()->first();
        }

        $body      = (array) ($request->getParsedBody() ?? []);
        $submitted = (array) ($body['pages'] ?? []);

        // Les préférences vont changer : la liste des pages doit être relue.
        $this->resetPagesListCache();

        // Réglages du site : mis à jour uniquement si la clé est présente
        // dans la requête POST (évite d'effacer les réglages lorsqu'on
        // enregistre uniquement une page guidée).
        if (array_key_exists('contact_email', $body)) {
            $this->setPreference(self::PREF_CONTACT_EMAIL, trim((string) $body['contact_email']));
        }

        $this->saveVisualHidingSettings($body);
        $this->saveFamilyNavigatorSettings($body);
        $this->ppdsStatisticsSaveSettings($body);

        // Réglage « Fiche de renseignement : n° de page guidée » RETIRÉ de
        // l'interface (15 déc. 2026). La préférence PREF_FICHE_PAGE reste
        // lue par ficheUrl() (jeton [[lien-fiche]]) si elle existe déjà en
        // base, mais elle n'est plus modifiable ici.
        if (array_key_exists('stats_url', $body)) {
            $stats_url = trim((string) $body['stats_url']);

            if ($stats_url !== '' && !$this->isSafeHttpUrl($stats_url)) {
                FlashMessages::addMessage('Pied de page : l’URL des statistiques doit être une URL HTTP ou HTTPS valide.', 'danger');
            } else {
                $this->setPreference(self::PREF_STATS_URL, $stats_url);
            }
        }

        if (array_key_exists('stats_label', $body)) {
            $this->setPreference(self::PREF_STATS_LABEL, trim((string) $body['stats_label']) ?: 'Statistiques');
        }


        // Bandeau téléversé (image depuis l'ordinateur de l'administrateur).
        $banner = $request->getUploadedFiles()['ppds_banner_file'] ?? null;

        if ($banner instanceof UploadedFileInterface
            && $banner->getError() === UPLOAD_ERR_OK
            && (int) $banner->getSize() > 0) {
            $ext  = strtolower(pathinfo((string) $banner->getClientFilename(), PATHINFO_EXTENSION));
            $mime = $this->uploadedFileMime($banner);
            $size = (int) $banner->getSize();

            if ($size > self::MAX_IMAGE_UPLOAD_BYTES || !isset(self::BANNER_EXTENSIONS[$ext]) || self::BANNER_EXTENSIONS[$ext] !== $mime) {
                FlashMessages::addMessage('Bandeau : format non pris en charge ou fichier trop volumineux (jpeg, png, gif ou webp, 5 Mo maximum).', 'danger');
            } else {
                if (!is_dir($this->bannerDir())) {
                    @mkdir($this->bannerDir(), 0755, true);
                }

                // Ancien fichier supprimé si la nouvelle extension diffère.
                foreach (array_keys(self::BANNER_EXTENSIONS) as $old) {
                    if ($old !== $ext && is_file($this->bannerDir() . 'banner.' . $old)) {
                        @unlink($this->bannerDir() . 'banner.' . $old);
                    }
                }

                try {
                    $banner->moveTo($this->bannerDir() . 'banner.' . $ext);
                    $this->setPreference(self::PREF_BANNER_EXT, $ext);
                } catch (\Throwable $e) {
                    FlashMessages::addMessage('Bandeau : échec de l’enregistrement du fichier (' . $e->getMessage() . ').', 'danger');
                }
            }
        }

        // Case « supprimer le bandeau ».
        if ((string) ($body['banner_delete'] ?? '') !== '') {
            $ext = (string) $this->getPreference(self::PREF_BANNER_EXT, '');

            if ($ext !== '' && is_file($this->bannerDir() . 'banner.' . $ext)) {
                @unlink($this->bannerDir() . 'banner.' . $ext);
            }

            $this->setPreference(self::PREF_BANNER_EXT, '');
        }

        // Favicon téléversé (mécanisme identique au bandeau ; dossier
        // public/ du module, servi directement — compatible pages perso
        // Free, sans réécriture d'URL).
        $favicon = $request->getUploadedFiles()['ppds_favicon_file'] ?? null;

        if ($favicon instanceof UploadedFileInterface
            && $favicon->getError() === UPLOAD_ERR_OK
            && (int) $favicon->getSize() > 0) {
            $ext  = strtolower(pathinfo((string) $favicon->getClientFilename(), PATHINFO_EXTENSION));
            $mime = $this->uploadedFileMime($favicon);
            $size = (int) $favicon->getSize();
            $mimes = ($ext === 'ico' && $mime === 'image/vnd.microsoft.icon')
                ? 'image/vnd.microsoft.icon'
                : (self::FAVICON_EXTENSIONS[$ext] ?? '');

            if ($size > self::MAX_IMAGE_UPLOAD_BYTES || $mimes === '' || $mimes !== $mime) {
                FlashMessages::addMessage('Favicon : format non pris en charge ou fichier trop volumineux (ico, png, gif ou jpeg, 5 Mo maximum).', 'danger');
            } else {
                if (!is_dir($this->bannerDir())) {
                    @mkdir($this->bannerDir(), 0755, true);
                }

                foreach (array_keys(self::FAVICON_EXTENSIONS) as $old) {
                    if ($old !== $ext && is_file($this->bannerDir() . 'favicon.' . $old)) {
                        @unlink($this->bannerDir() . 'favicon.' . $old);
                    }
                }

                try {
                    $favicon->moveTo($this->bannerDir() . 'favicon.' . $ext);
                    $this->setPreference(self::PREF_FAVICON_EXT, $ext);

                    // Publication à la racine du site (Firefox, outils
                    // externes) : copies favicon.ico, favicon-N.png, etc.
                    if (!$this->publishFavicon($ext)) {
                        FlashMessages::addMessage('Favicon : le dossier « public » du site n\'est pas inscriptible — le favicon reste actif via les pages du site, mais déposez une copie manuelle à la racine si besoin.', 'danger');
                    }
                } catch (\Throwable $e) {
                    FlashMessages::addMessage('Favicon : échec de l’enregistrement du fichier (' . $e->getMessage() . ').', 'danger');
                }
            }
        }

        // Case « supprimer le favicon ».
        if ((string) ($body['favicon_delete'] ?? '') !== '') {
            $ext = (string) $this->getPreference(self::PREF_FAVICON_EXT, '');

            if ($ext !== '' && is_file($this->bannerDir() . 'favicon.' . $ext)) {
                @unlink($this->bannerDir() . 'favicon.' . $ext);
            }

            // Retrait des copies racine publiées.
            $this->unpublishFavicon();

            $this->setPreference(self::PREF_FAVICON_EXT, '');
        }

        // MP3 téléversé (joué une fois, au premier clic du visiteur).
        $mp3 = $request->getUploadedFiles()['ppds_mp3_file'] ?? null;

        if ($mp3 instanceof UploadedFileInterface
            && $mp3->getError() === UPLOAD_ERR_OK
            && (int) $mp3->getSize() > 0) {
            $ext  = strtolower(pathinfo((string) $mp3->getClientFilename(), PATHINFO_EXTENSION));
            $mime = $this->uploadedFileMime($mp3);
            $size = (int) $mp3->getSize();

            if ($size > self::MAX_AUDIO_UPLOAD_BYTES || $ext !== 'mp3' || !in_array($mime, ['audio/mpeg', 'audio/mp3'], true)) {
                FlashMessages::addMessage('Musique : format non pris en charge ou fichier trop volumineux (mp3, 10 Mo maximum).', 'danger');
            } else {
                try {
                    if (!is_dir($this->bannerDir())) {
                        @mkdir($this->bannerDir(), 0755, true);
                    }

                    $mp3->moveTo($this->bannerDir() . 'musique.mp3');
                    $this->setPreference(self::PREF_MP3_EXT, 'mp3');
                } catch (\Throwable $e) {
                    FlashMessages::addMessage('Musique : échec de l’enregistrement du fichier (' . $e->getMessage() . ').', 'danger');
                }
            }
        }

        // Case « supprimer la musique ».
        if ((string) ($body['mp3_delete'] ?? '') !== '') {
            if (is_file($this->bannerDir() . 'musique.mp3')) {
                @unlink($this->bannerDir() . 'musique.mp3');
            }

            $this->setPreference(self::PREF_MP3_EXT, '');
        }

        foreach ($submitted as $i => $data) {
            $i    = (int) $i;
            $data = (array) $data;

            if ($i < 1) {
                continue;
            }

            $menu = trim((string) ($data['menu'] ?? ''));

            if ($menu === '') {
                // Champ « titre de menu » vidé : la page est supprimée.
                $this->deletePagePrefs($i);
                continue;
            }

            $this->setPreference(self::PREF_PAGE . $i . '_menu', $menu);
            $this->setPreference(self::PREF_PAGE . $i . '_title', trim((string) ($data['title'] ?? '')) ?: $menu);
            $this->setPreference(self::PREF_PAGE . $i . '_body', (string) ($data['body'] ?? ''));
            $this->setPreference(self::PREF_PAGE . $i . '_placement', in_array($data['placement'] ?? '', ['menu', 'top', 'footer', 'none'], true) ? $data['placement'] : 'menu');
          $this->setPreference(self::PREF_PAGE . $i . '_visibility', in_array($data['visibility'] ?? '', ['all', 'visitors', 'members', 'admin'], true) ? $data['visibility'] : 'all');
		  }

        // Retour : vers la page qui vient d'être éditée (?edit=N), ou vers la liste des pages.
        $target = $request->getUri()->getPath() . ' ' . (string) ($request->getQueryParams()['route'] ?? '');

        if (str_contains($target, '/ppds-site-settings')) {
            return redirect($this->ppdsUrl(self::PPDS_ROUTE_SETTINGS_URL, ['tree' => $tree->name()]));
        }

        $edited = trim((string) ($body['edit'] ?? ''));

        return redirect($this->ppdsUrl(self::ROUTE_PAGES_URL, [
            'tree' => $tree->name(),
            'edit' => $edited !== '' ? $edited : null,
        ]));
    }
}
