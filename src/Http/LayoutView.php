<?php
declare(strict_types=1);

namespace App\Http;

final class LayoutView
{
    public static function e(string $val): string
    {
        return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string, mixed>|null $session
     */
    public static function render(string $title, string $bodyHtml, ?array $session = null): string
    {
        $nav = '';
        if ($session !== null) {
            $csrf = self::e((string) $session['csrf_token']);
            $name = self::e((string) $session['full_name']);
            $stepAge = $session['step_up_age_seconds'] ?? null;
            $stepBadge = (is_int($stepAge) && $stepAge >= 0 && $stepAge <= 300)
                ? '<span class="badge badge-ok">Step-Up Active</span>'
                : '<a href="/step-up">Verify TOTP Step-Up</a>';
            $nav = '<nav class="nav" aria-label="Primary">'
                . '<a href="/">Overview</a>'
                . '<a href="/institution">Statutory Profile</a>'
                . '<a href="/roster">Roster &amp; Accounts</a>'
                . '<a href="/applications">Applications &amp; Fees</a>'
                . '<a href="/instrument">CHED Instrument</a>'
                . '<a href="/curriculum">Curriculum &amp; OBE</a>'
                . '<a href="/calculators">Calculators</a>'
                . '<a href="/workflow">Workflow &amp; Gates</a>'
                . '<a href="/roadmap">GR Roadmap</a>'
                . '<a href="/capa">CAPA &amp; Gate C</a>'
                . '<a href="/psg-catalog">PSG Catalog</a>'
                . '<a href="/vault">Artifact Vault</a>'
                . $stepBadge
                . '<span class="topbar-sub">' . $name . '</span>'
                . '<form method="post" action="/logout" class="inline-form">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<button type="submit" class="btn btn-secondary btn-sm">Sign Out</button>'
                . '</form></nav>';
        }

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e($title) . ' — ACTS Colleges RQAT Compliance Portal</title>'
            . '<link rel="icon" type="image/png" href="/assets/acts-seal.png">'
            . '<link rel="stylesheet" href="/assets/app.css">'
            . '</head><body>'
            . '<header class="topbar"><div class="brand-lockup">'
            . '<img src="/assets/acts-seal.png" alt="Asian Christian Technological School and Colleges, Inc. Official Seal" class="brand-seal" width="44" height="44">'
            . '<div><div class="topbar-brand">Asian Christian Technological School and Colleges, Inc.</div>'
            . '<div class="topbar-sub">ACTS Colleges (Est. 2008) — RQAT Compliance Portal</div></div></div>'
            . $nav . '</header>'
            . '<main class="container">' . $bodyHtml . '</main>'
            . '<footer class="portal-footer">Asian Christian Technological School and Colleges, Inc. (Est. 2008) &bull; CHED MORPHE &amp; IQAA Compliance Portal</footer>'
            . '<script type="module" src="/assets/app.js"></script>'
            . '</body></html>';
    }
}
