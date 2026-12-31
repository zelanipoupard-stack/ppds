<?php

declare(strict_types=1);


trait PpdsAnnuaireAddressTrait
{
    /**
     * Adresse postale d'une fiche (bloc 1 ADDR + sous-lignes).
     */
    private function annuaireAddressText(string $addr_block): string
    {
        $parts = [];

        foreach (explode("\n", $addr_block) as $line) {
            if (preg_match('/^1 ADDR ?(.*)$/', $line, $m) === 1) {
                $parts[] = trim($m[1]);
            } elseif (preg_match('/^2 (ADR1|ADR2|CITY|STAE|STAL|POST|CTRY|CONT) ?(.*)$/', $line, $m) === 1) {
                $parts[] = trim($m[2]);
            }
        }

        return implode('<br>', array_map(
            static fn (string $p): string => e($p),
            array_filter($parts, static fn (string $p): bool => $p !== '')
        ));
    }

    /**
     * découpe un bloc 1 ADDR en valeurs de formulaire
     * (lignes d'adresse, code postal, ville, pays).
     *
     * @return array{lines:list<string>, postal:string, ville:string, pays:string}
     */
    private function annuaireAddressParts(string $addr_block): array
    {
        $lines  = [];
        $postal = '';
        $ville  = '';
        $pays   = '';

        foreach (explode("\n", $addr_block) as $line) {
            if (preg_match('/^1 ADDR ?(.*)$/', $line, $m) === 1) {
                $lines[] = trim($m[1]);
            } elseif (preg_match('/^2 CONT ?(.*)$/', $line, $m) === 1) {
                $lines[] = trim($m[1]);
            } elseif (preg_match('/^2 CONC ?(.*)$/', $line, $m) === 1) {
                $lines[] = (array_pop($lines) ?? '') . trim($m[1]);
            } elseif (preg_match('/^2 POST ?(.*)$/', $line, $m) === 1) {
                $postal = trim($m[1]);
            } elseif (preg_match('/^2 CITY ?(.*)$/', $line, $m) === 1) {
                $ville = trim($m[1]);
            } elseif (preg_match('/^2 CTRY ?(.*)$/', $line, $m) === 1) {
                $pays = trim($m[1]);
            }
        }

        return [
            'lines'  => array_values(array_filter($lines, static fn (string $l): bool => $l !== '')),
            'postal' => $postal,
            'ville'  => $ville,
            'pays'   => $pays,
        ];
    }

    /**
     * lit les coordonnées d'une fiche : d'abord les sous-étiquettes de
     * niveau 2 des résidences « 1 RESI » (GEDCOM 5.5), puis les anciens
     * faits de niveau 1 (ADDR, PHON, EMAIL). Le bloc ADDR est renvoyé
     * renivellé (« 1 ADDR », « 2 CONT »…) pour les helpers d'affichage.
     *
     * @return array{addr_block:string, phone:string, email:string}
     */
    private function annuaireContactFromGedcom(string $gedcom): array
    {
        $blocks = $this->level1Blocks($gedcom);

        $addr_block = '';
        $phone      = '';
        $email      = '';

        foreach ($blocks['RESI'] ?? [] as $resi) {
            $addr_lines = [];
            $capture    = false;

            foreach (explode("\n", str_replace("\r", '', $resi)) as $line) {
                if (preg_match('/^2 ADDR(?: (.*))?$/', $line, $m) === 1) {
                    $capture      = true;
                    $addr_lines[] = '1 ADDR' . (($m[1] ?? '') !== '' ? ' ' . $m[1] : '');
                    continue;
                }

                if ($capture && preg_match('/^3 (.*)$/', $line, $m) === 1) {
                    $addr_lines[] = '2 ' . $m[1];
                    continue;
                }

                $capture = false;

                if ($phone === '' && preg_match('/^2 PHON ?(.+)$/', $line, $m) === 1) {
                    $phone = trim($m[1]);
                }

                if ($email === '' && preg_match('/^2 EMAIL ?(.+)$/', $line, $m) === 1) {
                    $email = trim($m[1]);
                }
            }

            if ($addr_block === '' && $addr_lines !== []) {
                $addr_block = implode("\n", $addr_lines);
            }
        }

        if ($addr_block === '' && ($blocks['ADDR'][0] ?? '') !== '') {
            $addr_block = $blocks['ADDR'][0];
        }

        if ($phone === '' && preg_match('/^1 PHON ?(.+)$/m', $blocks['PHON'][0] ?? '', $m) === 1) {
            $phone = trim($m[1]);
        }

        if ($email === '' && preg_match('/^1 EMAIL ?(.+)$/m', $blocks['EMAIL'][0] ?? '', $m) === 1) {
            $email = trim($m[1]);
        }

        return ['addr_block' => $addr_block, 'phone' => $phone, 'email' => $email];
    }

    /**
     * valeur GEDCOM sûre (pas de retour à la ligne ni de
     * caractère de contrôle).
     */
    private function contactCleanValue(string $value): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);
        $value = strip_tags($value);

        return trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '');
    }
}
