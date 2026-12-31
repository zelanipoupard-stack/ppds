<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Module\ModuleThemeInterface;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\Site;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

trait PpdsThemeTrait
{
    /**
     * Changement de palette (POST depuis le menu, data-wt-post-url).
     */
    public function postPaletteAction(ServerRequestInterface $request): ResponseInterface
    {
        $user    = Validator::attributes($request)->user();
        $palette = Validator::queryParams($request)->isInArrayKeys($this->fwPalettes())->string('palette');

        $user->setPreference('fa-palette', $palette);

        // Le choix d'un admin devient le défaut du site (visiteurs inclus).
        if (Auth::isAdmin($user)) {
            Site::setPreference('FA_DEFAULT_PALETTE', $palette);
        }

        Session::put('fa-palette', $palette);

        return response();
    }

    /**
     * Palettes actives : sepia SEULE (choix utilisateur). Une préférence
     * personnelle ou un réglage de site antérieur retombe automatiquement
     * sur sepia.
     *
     * @return array<string,string>
     */
    private function fwPalettes(): array
    {
        return [
            'sepia' => 'Sepia',
        ];
    }

    private function fwPalette(): string
    {
        // Connecté : préférence personnelle.
        $palette = Auth::user()->getPreference('fa-palette');

        // Sinon : choix fait plus tôt dans la session.
        if ($palette === '') {
            $palette = Session::get('fa-palette');
            $palette = is_string($palette) ? $palette : '';
        }

        // Sinon : réglage par défaut du site.
        if ($palette === '') {
            $palette = (string) Site::getPreference('FA_DEFAULT_PALETTE', self::FW_PALETTE_DEFAULT);
        }

        return isset($this->fwPalettes()[$palette]) ? $palette : self::FW_PALETTE_DEFAULT;
    }

    /* ---------------------------------------------------------------------
     * RENSEIGNEMENTS MANQUANTS (ex-module custom-missingdata, absorbé v0.8.0)
     * ------------------------------------------------------------------ */

    /**
     * Entrée de menu, uniquement pour les visiteurs connectés.
     */
    /**
     * ppds est-il le thème actif de la requête ? (UseTheme installe le
     * thème courant dans le conteneur.)
     */
    private function isActiveTheme(): bool
    {
        try {
            return Registry::container()->get(ModuleThemeInterface::class) === $this;
        } catch (\Throwable) {
            return false;
        }
    }
}
