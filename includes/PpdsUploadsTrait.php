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

trait PpdsUploadsTrait
{
    private function uploadedFileMime(UploadedFileInterface $file): string
    {
        $path = $file->getStream()->getMetadata('uri');

        if (!is_string($path) || $path === '' || !is_file($path) || !function_exists('mime_content_type')) {
            return '';
        }

        $mime = mime_content_type($path);

        return is_string($mime) ? $mime : '';
    }

    /**
     * Dossier public du module : images téléversées par l'administrateur
     * (bandeau…). Directement accessibles par URL (aucune dépendance à la
     * réécriture d'URL de l'hébergeur).
     */
    private function bannerDir(): string
    {
        return self::PPDS_MODULE_ROOT . '/public/';
    }

    /**
     * URL publique du bandeau téléversé (chaîne vide si aucun).
     * Le paramètre v= (date de modification) invalide le cache navigateur
     * à chaque nouveau téléversement.
     */
    private function bannerUrl(): string
    {
        $ext = (string) $this->getPreference(self::PREF_BANNER_EXT, '');

        if ($ext === '' || !is_file($this->bannerDir() . 'banner.' . $ext)) {
            return '';
        }

        $mtime = @filemtime($this->bannerDir() . 'banner.' . $ext);

        return $this->webtreesBasePath() . 'modules_v4/ppds/public/banner.' . $ext . '?v=' . ($mtime !== false ? $mtime : self::VERSION);
    }

    /**
     * Favicon téléversé : URL publique directe (comme le bandeau), dans le
     * dossier public/ du module — AUCUNE réécriture d'URL ni .htaccess
     * nécessaire (pages perso Free : les fichiers servis directement sous
     * modules_v4/ fonctionnent ; le paramètre v= (mtime) contourne le
     * cache agressif de l'hébergeur).
     */
    private function faviconUrl(): string
    {
        $ext = (string) $this->getPreference(self::PREF_FAVICON_EXT, '');

        if ($ext === '' || !isset(self::FAVICON_EXTENSIONS[$ext]) || !is_file($this->bannerDir() . 'favicon.' . $ext)) {
            return '';
        }

        $mtime = @filemtime($this->bannerDir() . 'favicon.' . $ext);

        return $this->webtreesBasePath() . 'modules_v4/ppds/public/favicon.' . $ext . '?v=' . ($mtime !== false ? $mtime : self::VERSION);
    }

    /**
     * MP3 téléversé : URL publique directe (dossier public/ du module,
     * servi directement — compatible pages perso Free, sans réécriture).
     */
    private function mp3Url(): string
    {
        $ext = (string) $this->getPreference(self::PREF_MP3_EXT, '');

        if ($ext === '' || !is_file($this->bannerDir() . 'musique.' . $ext)) {
            return '';
        }

        $mtime = @filemtime($this->bannerDir() . 'musique.' . $ext);

        return $this->webtreesBasePath() . 'modules_v4/ppds/public/musique.' . $ext . '?v=' . ($mtime !== false ? $mtime : self::VERSION);
    }

    /**
     * Publication du favicon à la RACINE du site (dossier public/ de
     * webtrees) : Firefox et quelques outils vont chercher les fichiers
     * physiques (favicon.ico, favicon-32.png, apple-touch-icon.png…)
     * en court-circuitant les balises <link>. Le module écrit donc des
     * copies à chaque téléversement (redimensionnées si GD est
     * disponible, sinon copies de l'image source) et les supprime à la
     * suppression du favicon — plus aucune manipulation FTP manuelle.
     *
     * @return bool false si le dossier n'est pas inscriptible (le favicon
     *              du module reste fonctionnel via la balise <link>).
     */
    private function publishFavicon(string $ext): bool
    {
        $source = $this->bannerDir() . 'favicon.' . $ext;

        if (!is_file($source)) {
            return false;
        }

        // Racine du site : modules_v4/ppds/module.php → deux niveaux au-dessus.
        $public = dirname(self::PPDS_MODULE_ROOT, 2) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR;

        if (!is_dir($public) || !is_writable($public)) {
            return false;
        }

        // Copie brute pour favicon.ico (les navigateurs lisent le contenu
        // réel, une image png/gif/svg y est acceptée) et pour apple-touch.
        @copy($source, $public . 'favicon.ico');
        @copy($source, $public . 'apple-touch-icon.png');

        // Copies dimensionnées : GD si disponible, sinon copie simple.
        $sizes  = [16, 32, 128, 132, 152, 167, 180, 192];
        $scaled = extension_loaded('gd') && in_array($ext, ['png', 'gif', 'jpg', 'jpeg', 'webp'], true)
            && (bool) (function_exists('imagecreatetruecolor'));

        foreach ($sizes as $size) {
            $target = $public . 'favicon-' . $size . '.png';

            if ($scaled && $this->resizeImage($source, $ext, $target, $size)) {
                continue;
            }

            @copy($source, $target);
        }

        return true;
    }

    /**
     * Retrait des copies racine publiées (suppression du favicon).
     */
    private function unpublishFavicon(): void
    {
        $public = dirname(self::PPDS_MODULE_ROOT, 2) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR;

        if (!is_dir($public)) {
            return;
        }

        @unlink($public . 'favicon.ico');
        @unlink($public . 'apple-touch-icon.png');

        foreach ([16, 32, 128, 132, 152, 167, 180, 192] as $size) {
            @unlink($public . 'favicon-' . $size . '.png');
        }
    }

    /**
     * Redimensionnement d'image avec GD (carré, qualité correcte).
     */
    private function resizeImage(string $source, string $ext, string $target, int $size): bool
    {
        try {
            $image = match ($ext) {
                'png'  => @imagecreatefrompng($source),
                'gif'  => @imagecreatefromgif($source),
                'jpg', 'jpeg' => @imagecreatefromjpeg($source),
                'webp' => @imagecreatefromwebp($source),
                default => false,
            };

            if ($image === false) {
                return false;
            }

            $width  = (int) imagesx($image);
            $height = (int) imagesy($image);
            $side   = min($width, $height);

            // Recadrage carré centré puis mise à l'échelle (fond transparent).
            $square = imagecreatetruecolor($size, $size);

            if ($square === false) {
                imagedestroy($image);
                return false;
            }

            imagealphablending($square, false);
            imagesavealpha($square, true);
            $transparent = imagecolorallocatealpha($square, 0, 0, 0, 127);
            imagefilledrectangle($square, 0, 0, $size, $size, $transparent);
            imagecopyresampled(
                $square, $image,
                0, 0, (int) (($width - $side) / 2), (int) (($height - $side) / 2),
                $size, $size, $side, $side
            );

            $ok = imagepng($square, $target);

            imagedestroy($image);
            imagedestroy($square);

            return (bool) $ok;
        } catch (\Throwable) {
            return false;
        }
    }
}
