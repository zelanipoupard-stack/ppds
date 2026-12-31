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
    private const array PUBLIC_COLOR_DEFAULTS = [
        'background' => '#f8fafc',
        'card' => '#ffffff',
        'text' => '#1f2937',
        'primary' => '#1d4ed8',
        'link' => '#1d4ed8',
        'button' => '#1d4ed8',
        'border' => '#dbe2ea',
    ];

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
     * @return array<string,string>
     */
    private function fwPalettes(): array
    {
        return [
            'sepia' => 'Sepia',
            'light' => 'Clair',
            'dark' => 'Sombre',
            'coffeeandcream' => 'Café au lait',
            'tealtop' => 'Bleu sarcelle',
            'bluelagoon' => 'Lagon bleu',
            'sage' => 'Sage',
            'belgianchocolate' => 'Chocolat belge',
            'nocturnal' => 'Nocturne',
            'custom' => 'Personnalisé',
        ];
    }

    private function publicPaletteSetting(): ?string
    {
        try {
            $palette = $this->getPreference(self::PREF_PUBLIC_PALETTE, '');
        } catch (\Throwable) {
            return null;
        }

        return is_string($palette) && isset($this->fwPalettes()[$palette]) ? $palette : null;
    }

    private function publicPalette(): string
    {
        $palette = $this->publicPaletteSetting();

        if ($palette !== null) {
            return $palette;
        }

        try {
            $palette = (string) Site::getPreference('FA_DEFAULT_PALETTE', self::FW_PALETTE_DEFAULT);
        } catch (\Throwable) {
            $palette = self::FW_PALETTE_DEFAULT;
        }

        return isset($this->fwPalettes()[$palette]) ? $palette : self::FW_PALETTE_DEFAULT;
    }

    private function publicColors(): array
    {
        try {
            $stored = $this->getPreference(self::PREF_PUBLIC_COLORS, '');
        } catch (\Throwable) {
            $stored = '';
        }

        $decoded = is_string($stored) && $stored !== '' ? json_decode($stored, true) : [];
        $colors = self::PUBLIC_COLOR_DEFAULTS;

        if (is_array($decoded)) {
            foreach ($colors as $key => $default) {
                $value = $decoded[$key] ?? '';

                if (is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1) {
                    $colors[$key] = strtoupper($value);
                }
            }
        }

        return $colors;
    }

    private function fwPalette(): string
    {
        $public = $this->publicPaletteSetting();

        if ($public !== null) {
            return $public;
        }

        // Connecté : préférence personnelle.
        $user = Auth::user();
        $palette = $user === null ? '' : $user->getPreference('fa-palette');

        // Sinon : choix fait plus tôt dans la session.
        if ($palette === '') {
            $palette = Session::get('fa-palette');
            $palette = is_string($palette) ? $palette : '';
        }

        // Sinon : réglage par défaut du site.
        if ($palette === '') {
            try {
                $palette = (string) Site::getPreference('FA_DEFAULT_PALETTE', self::FW_PALETTE_DEFAULT);
            } catch (\Throwable) {
                $palette = self::FW_PALETTE_DEFAULT;
            }
        }

        return isset($this->fwPalettes()[$palette]) ? $palette : self::FW_PALETTE_DEFAULT;
    }

    private function fwPaletteCss(string $palette): string
    {
        if (!isset($this->fwPalettes()[$palette])) {
            $palette = self::FW_PALETTE_DEFAULT;
        }

        if ($palette === 'sepia') {
            return self::FW_CSS_SEPIA;
        }

        $css = '';

        foreach ($this->fwPaletteVariables($palette) as $name => $value) {
            $css .= '  ' . $name . ': ' . $value . ";\n";
        }

        return self::FW_CSS_SEPIA . "\n@media screen {\n:root {\n" . $css . "}\n}\n";
    }

    private function fwPaletteVariables(string $palette): array
    {
        $light = [
            '--fa-bg' => '#f8fafc',
            '--fa-fg' => '#1f2937',
            '--fa-muted' => '#64748b',
            '--fa-card' => '#ffffff',
            '--fa-border' => '#dbe2ea',
            '--fa-primary' => '#1d4ed8',
            '--fa-accent' => '#2563eb',
            '--fa-accent-lt' => '#60a5fa',
            '--fa-link' => '#1d4ed8',
            '--fa-link-hover' => '#1e3a8a',
            '--fa-link-rgb' => '29, 78, 216',
            '--fa-link-hover-rgb' => '30, 58, 138',
            '--fa-header-bg' => '#ffffff',
            '--fa-header-fg' => '#1f2937',
            '--fa-header-fg-muted' => 'rgba(31, 41, 55, .65)',
            '--fa-header-accent' => '#2563eb',
            '--fa-table-head-bg' => '#eff6ff',
            '--fa-table-stripe' => 'rgba(29, 78, 216, .04)',
            '--fa-table-hover' => 'rgba(37, 99, 235, .10)',
            '--fa-input-bg' => '#ffffff',
            '--fa-input-border' => '#cbd5e1',
            '--fa-focus-ring' => 'rgba(37, 99, 235, .35)',
            '--fa-btn-bg' => '#1d4ed8',
            '--fa-btn-fg' => '#ffffff',
            '--fa-btn-hover-bg' => '#1e40af',
            '--fa-sex-m' => '#60a5fa',
            '--fa-sex-f' => '#f472b6',
            '--fa-sex-u' => '#a3e635',
            '--fa-sex-x' => '#fbbf24',
            '--fa-sex-m-bg' => '#eff6ff',
            '--fa-sex-f-bg' => '#fdf2f8',
            '--fa-sex-u-bg' => '#f7fee7',
            '--fa-sex-x-bg' => '#fffbeb',
            '--fa-chart-line' => '#94a3b8',
            '--fa-chart-box-bg' => '#ffffff',
            '--fa-shadow' => '0 2px 10px rgba(31, 41, 55, .18)',
        ];

        $dark = array_merge($light, [
            '--fa-bg' => '#111827',
            '--fa-fg' => '#f3f4f6',
            '--fa-muted' => '#9ca3af',
            '--fa-card' => '#1f2937',
            '--fa-border' => '#374151',
            '--fa-primary' => '#93c5fd',
            '--fa-accent' => '#60a5fa',
            '--fa-accent-lt' => '#3b82f6',
            '--fa-link' => '#93c5fd',
            '--fa-link-hover' => '#dbeafe',
            '--fa-link-rgb' => '147, 197, 253',
            '--fa-link-hover-rgb' => '219, 234, 254',
            '--fa-header-bg' => '#0b1220',
            '--fa-header-fg' => '#f3f4f6',
            '--fa-header-fg-muted' => 'rgba(243, 244, 246, .65)',
            '--fa-header-accent' => '#60a5fa',
            '--fa-table-head-bg' => '#273449',
            '--fa-table-stripe' => 'rgba(147, 197, 253, .06)',
            '--fa-table-hover' => 'rgba(96, 165, 250, .16)',
            '--fa-input-bg' => '#111827',
            '--fa-input-border' => '#4b5563',
            '--fa-focus-ring' => 'rgba(96, 165, 250, .45)',
            '--fa-btn-bg' => '#2563eb',
            '--fa-btn-fg' => '#ffffff',
            '--fa-btn-hover-bg' => '#1d4ed8',
            '--fa-sex-m' => '#60a5fa',
            '--fa-sex-f' => '#f9a8d4',
            '--fa-sex-u' => '#bef264',
            '--fa-sex-x' => '#fcd34d',
            '--fa-sex-m-bg' => '#1e3a5f',
            '--fa-sex-f-bg' => '#4c1d3a',
            '--fa-sex-u-bg' => '#365314',
            '--fa-sex-x-bg' => '#78350f',
            '--fa-chart-line' => '#6b7280',
            '--fa-chart-box-bg' => '#1f2937',
            '--fa-shadow' => '0 2px 10px rgba(0, 0, 0, .35)',
        ]);

        if ($palette === 'sepia') {
            return [];
        }

        if ($palette === 'dark') {
            return $dark;
        }

        if ($palette === 'light') {
            return $light;
        }

        $webtrees = [
            'coffeeandcream' => ['#d4c7a7', '#93724f', '#93724f', '#f4ead1', '#553e2f', '#ffffff'],
            'tealtop' => ['#34775a', '#52bf90', '#51b389', '#d2f4e6', '#ffffff', '#ffffff'],
            'bluelagoon' => ['#5ab5ee', '#2385c2', '#5ab5ee', '#e6f5ff', '#ffffff', '#ffffff'],
            'sage' => ['#767647', '#ccccaa', '#ccccaa', '#eeeedd', '#333333', '#ffffff'],
            'belgianchocolate' => ['#971702', '#311900', '#af2604', '#f6edd5', '#ffffff', '#ffffff'],
            'nocturnal' => ['#0a2352', '#9fa8d5', '#6a78be', '#e0e1f0', '#ffffff', '#ffffff'],
        ];

        if (isset($webtrees[$palette])) {
            $colors = $webtrees[$palette];
            $base = $this->fwIsDark($colors[3]) ? $dark : $light;

            return array_merge($base, $this->fwWebtreesPalette($colors));
        }

        $colors = $this->publicColors();
        $base = $this->fwIsDark($colors['background']) ? $dark : $light;
        $link_hover = $this->fwIsDark($colors['link'])
            ? $this->fwShade($colors['link'], -20)
            : $this->fwShade($colors['link'], 20);
        $button_hover = $this->fwIsDark($colors['button'])
            ? $this->fwShade($colors['button'], 20)
            : $this->fwShade($colors['button'], -20);

        return array_merge($base, [
            '--fa-bg' => $colors['background'],
            '--fa-fg' => $colors['text'],
            '--fa-muted' => $this->fwIsDark($colors['text'])
                ? $this->fwShade($colors['text'], -25)
                : $this->fwShade($colors['text'], 30),
            '--fa-card' => $colors['card'],
            '--fa-border' => $colors['border'],
            '--fa-primary' => $colors['primary'],
            '--fa-accent' => $colors['primary'],
            '--fa-accent-lt' => $this->fwShade($colors['primary'], 20),
            '--fa-link' => $colors['link'],
            '--fa-link-hover' => $link_hover,
            '--fa-link-rgb' => $this->fwRgb($colors['link']),
            '--fa-link-hover-rgb' => $this->fwRgb($link_hover),
            '--fa-header-bg' => $colors['card'],
            '--fa-header-fg' => $colors['text'],
            '--fa-header-fg-muted' => $this->fwRgba($colors['text'], .65),
            '--fa-header-accent' => $colors['primary'],
            '--fa-table-head-bg' => $this->fwIsDark($colors['card'])
                ? $this->fwShade($colors['card'], 8)
                : $this->fwShade($colors['card'], -5),
            '--fa-table-stripe' => $this->fwRgba($colors['primary'], .05),
            '--fa-table-hover' => $this->fwRgba($colors['primary'], .12),
            '--fa-input-bg' => $colors['card'],
            '--fa-input-border' => $colors['border'],
            '--fa-focus-ring' => $this->fwRgba($colors['primary'], .35),
            '--fa-btn-bg' => $colors['button'],
            '--fa-btn-fg' => $this->fwIsDark($colors['button']) ? '#ffffff' : '#1f2937',
            '--fa-btn-hover-bg' => $button_hover,
            '--fa-chart-line' => $colors['border'],
            '--fa-chart-box-bg' => $colors['card'],
            '--fa-shadow' => '0 2px 10px ' . $this->fwRgba($colors['text'], .18),
        ]);
    }

    private function fwWebtreesPalette(array $colors): array
    {
        $header = $colors[0];
        $secondary = $colors[1];
        $accent = $colors[2];
        $background = $colors[3];
        $darkBackground = $this->fwIsDark($background);
        $text = $colors[4];

        if ($darkBackground === $this->fwIsDark($text)) {
            $text = $darkBackground ? '#f3f4f6' : '#333333';
        }

        $headerText = $this->fwIsDark($header) ? $colors[4] : $colors[5];

        if ($this->fwIsDark($header) === $this->fwIsDark($headerText)) {
            $headerText = $this->fwIsDark($header) ? '#ffffff' : '#1f2937';
        }

        $link = $this->fwIsDark($secondary) ? $secondary : $this->fwShade($secondary, -35);
        $linkHover = $this->fwIsDark($link) ? $this->fwShade($link, -20) : $this->fwShade($link, 20);
        $muted = $this->fwIsDark($text) ? $this->fwShade($text, 30) : $this->fwShade($text, -25);
        $card = $darkBackground ? $this->fwShade($background, 8) : '#ffffff';
        $border = $darkBackground ? $this->fwShade($background, 20) : $this->fwShade($background, -15);
        $buttonHover = $this->fwIsDark($header) ? $this->fwShade($header, 20) : $this->fwShade($header, -20);

        return [
            '--fa-bg' => $background,
            '--fa-fg' => $text,
            '--fa-muted' => $muted,
            '--fa-card' => $card,
            '--fa-border' => $border,
            '--fa-primary' => $link,
            '--fa-accent' => $accent,
            '--fa-accent-lt' => $header,
            '--fa-link' => $link,
            '--fa-link-hover' => $linkHover,
            '--fa-link-rgb' => $this->fwRgb($link),
            '--fa-link-hover-rgb' => $this->fwRgb($linkHover),
            '--fa-header-bg' => $header,
            '--fa-header-fg' => $headerText,
            '--fa-header-fg-muted' => $this->fwRgba($headerText, .65),
            '--fa-header-accent' => $accent,
            '--fa-table-head-bg' => $darkBackground ? $this->fwShade($background, 8) : $this->fwShade($background, -5),
            '--fa-table-stripe' => $this->fwRgba($secondary, .05),
            '--fa-table-hover' => $this->fwRgba($secondary, .12),
            '--fa-input-bg' => $card,
            '--fa-input-border' => $border,
            '--fa-focus-ring' => $this->fwRgba($accent, .35),
            '--fa-btn-bg' => $header,
            '--fa-btn-fg' => $headerText,
            '--fa-btn-hover-bg' => $buttonHover,
            '--fa-chart-line' => $border,
            '--fa-chart-box-bg' => $card,
            '--fa-shadow' => '0 2px 10px ' . $this->fwRgba($text, .18),
        ];
    }

    private function fwPaletteDescription(string $palette): string
    {
        return match ($palette) {
            'sepia' => 'Papier ancien, brun et bronze',
            'light' => 'Fond clair et bleu ardoise',
            'dark' => 'Fond gris nuit et texte clair',
            'coffeeandcream' => 'Crème, beige et caramel',
            'tealtop' => 'Vert-bleu émeraude',
            'bluelagoon' => 'Bleu ciel clair',
            'sage' => 'Vert sauge grisé',
            'belgianchocolate' => 'Acajou, brun rouge et crème',
            'nocturnal' => 'Bleu nuit et lavande',
            default => 'Vos propres couleurs',
        };
    }

    private function fwPreviewColors(string $palette): array
    {
        if ($palette === 'sepia') {
            $colors = [
                'background' => '#eee1c2',
                'card' => '#f8f0d9',
                'header' => '#ece1cc',
                'headerText' => '#3a2f24',
                'text' => '#3a2f24',
                'primary' => '#5b4632',
                'link' => '#8a4a1f',
                'button' => '#5b4632',
                'border' => '#d6c69f',
            ];
        } else {
            $variables = $this->fwPaletteVariables($palette);
            $colors = [
                'background' => $variables['--fa-bg'],
                'card' => $variables['--fa-card'],
                'header' => $variables['--fa-header-bg'],
                'headerText' => $variables['--fa-header-fg'],
                'text' => $variables['--fa-fg'],
                'primary' => $variables['--fa-primary'],
                'link' => $variables['--fa-link'],
                'button' => $variables['--fa-btn-bg'],
                'border' => $variables['--fa-border'],
            ];
        }

        $colors['buttonText'] = $this->fwIsDark($colors['button']) ? '#ffffff' : '#1f2937';
        $colors['description'] = $this->fwPaletteDescription($palette);

        return $colors;
    }

    private function fwRgb(string $hex): string
    {
        $hex = ltrim($hex, '#');

        return implode(', ', [
            hexdec(substr($hex, 0, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 4, 2)),
        ]);
    }

    private function fwRgba(string $hex, float $alpha): string
    {
        return 'rgba(' . $this->fwRgb($hex) . ', ' . number_format($alpha, 2, '.', '') . ')';
    }

    private function fwShade(string $hex, int $amount): string
    {
        $hex = ltrim($hex, '#');
        $amount = max(-100, min(100, $amount));
        $offset = (int) round(255 * $amount / 100);
        $r = max(0, min(255, hexdec(substr($hex, 0, 2)) + $offset));
        $g = max(0, min(255, hexdec(substr($hex, 2, 2)) + $offset));
        $b = max(0, min(255, hexdec(substr($hex, 4, 2)) + $offset));

        return sprintf('#%02x%02x%02x', $r, $g, $b);
    }

    private function fwIsDark(string $hex): bool
    {
        $hex = ltrim($hex, '#');
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) < 128;
    }

    private function visualHidingCss(): string
    {
        if (Auth::check()) {
            return '';
        }

        try {
            $enabled = (string) $this->getPreference(self::PREF_VISUAL_HIDE_ENABLED, '') === '1';
            $relation_facts = (string) $this->getPreference(self::PREF_VISUAL_HIDE_RELATION_FACTS, '') === '1';
            $show_relatives = (string) $this->getPreference(self::PREF_VISUAL_HIDE_SHOW_RELATIVES, '') === '1';
            $header_search = (string) $this->getPreference(self::PREF_VISUAL_HIDE_HEADER_SEARCH, '') === '1';
        } catch (\Throwable) {
            return '';
        }

        if (!$enabled) {
            return '';
        }

        $css = '';

        if ($relation_facts) {
            $css .= '.wt-relation-fact{display:none!important;}';
        }
        if ($show_relatives) {
            $css .= '#show-relatives-facts{display:none!important;}label:has(#show-relatives-facts){display:none!important;}';
        }
        if ($header_search) {
            $css .= '.wt-header-search{display:none!important;}';
        }

        return $css === '' ? '' : '<style>' . $css . '</style>';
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
