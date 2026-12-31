<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Tree;

trait PpdsContactLinksTrait
{
    /** Adresse mail de contact (vide = aucun lien mail généré). */
    private function contactEmail(): string
    {
        return trim((string) $this->getPreference(self::PREF_CONTACT_EMAIL, ''));
    }

    private function isSafeHttpUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    /** mailto: complet (vide si aucun mail configuré). */
    private function contactMailto(string $subject = '', string $body = ''): string
    {
        $email = $this->contactEmail();

        if ($email === '') {
            return '';
        }

        $url = 'mailto:' . $email;

        if ($subject !== '') {
            $url .= '?subject=' . rawurlencode($subject);
        }

        if ($body !== '') {
            $url .= ($subject !== '' ? '&' : '?') . 'body=' . rawurlencode($body);
        }

        return $url;
    }

    /** URL de la page guidée « Fiche de renseignement » (vide si non configurée). */
    private function ficheUrl(Tree $tree): string
    {
        $index = (int) $this->getPreference(self::PREF_FICHE_PAGE, '0');

        if ($index < 1) {
            return '';
        }

        return $this->ppdsUrl(self::ROUTE_PAGE_URL, ['tree' => $tree->name(), 'p' => $index]);
    }
}
