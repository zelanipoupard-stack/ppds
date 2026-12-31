<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Individual;

trait PpdsTabTrait
{
    public function hasTabContent(Individual $individual): bool
    {
        // L'onglet n'existe que pour les membres connectés.
        if (!Auth::check() || !$individual->canShow() || !$individual->canShowName()) {
            return false;
        }

        return $individual->childFamilies()->count() > 0
            || $individual->spouseFamilies()->count() > 0;
    }

    public function isGrayedOut(Individual $individual): bool
    {
        return false;
    }

    public function canLoadAjax(): bool
    {
        return true;
    }
}
