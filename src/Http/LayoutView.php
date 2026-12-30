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
        $sidebar = '';
        $userBar = '';
        if ($session !== null) {
            $csrf = self::e((string) $session['csrf_token']);
            $name = self::e((string) $session['full_name']);
            $stepAge = $session['step_up_age_seconds'] ?? null;
            $stepBadge = (is_int($stepAge) && $stepAge >= 0 && $stepAge <= 300)
                ? '<span class="badge bg-success">Step-Up Active</span>'
                : '<a class="btn btn-outline-light btn-sm" href="/step-up">Verify TOTP Step-Up</a>';
            $currentPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
            $activeAppId = (int) ($_GET['application_id'] ?? $_POST['application_id'] ?? 0);
            $q = $activeAppId > 0 ? '?application_id=' . $activeAppId : '';
            $navLink = static function (string $href, string $label) use ($currentPath): string {
                $hrefPath = (string) (parse_url($href, PHP_URL_PATH) ?: '/');
                $isActive = $currentPath === $hrefPath;
                $cls = $isActive ? ' class="sidebar-active" aria-current="page"' : '';
                return '<a href="' . self::e($href) . '"' . $cls . '>' . $label . '</a>';
            };
            $sidebar = '<aside class="sidebar" aria-label="Primary">'
                . '<div class="sidebar-group">Overview</div>'
                . $navLink('/', 'GP / GR Dashboard')
                . $navLink('/my-tasks', 'My Tasks &amp; Reviews')
                . '<div class="sidebar-group">Program Case</div>'
                . $navLink('/institution', '1. School Permits')
                . $navLink('/applications', '2. Programs &amp; Fees')
                . $navLink('/instrument' . $q, '3. CHED Checklist')
                . $navLink('/curriculum' . $q, 'Curriculum &amp; OBE')
                . $navLink('/calculators' . $q, '4. Numbers')
                . '<div class="sidebar-group">Review &amp; Finalization</div>'
                . $navLink('/vault', '5. Files')
                . $navLink('/workflow' . $q, '6. Approvals')
                . $navLink('/capa' . $q, '7. Fix Findings')
                . $navLink('/roadmap' . $q, 'GR Roadmap')
                . '<div class="sidebar-group">Administration</div>'
                . $navLink('/roster', 'Roster')
                . $navLink('/psg-catalog', 'PSG Rules')
                . '</aside>';
            $userBar = '<div class="d-flex align-items-center gap-2 flex-wrap">'
                . $stepBadge
                . '<span class="topbar-sub">' . $name . '</span>'
                . '<form method="post" action="/logout" class="inline-form">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<button type="submit" class="btn btn-secondary btn-sm">Sign Out</button>'
                . '</form></div>';
        }

        $shellBody = $session !== null
            ? '<div class="app-shell">' . $sidebar . '<main id="main-content" class="main-panel container-fluid py-3">' . $bodyHtml . '</main></div>'
            : '<main id="main-content" class="container py-4">' . $bodyHtml . '</main>';

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e($title) . ' — ACTS Colleges RQAT Compliance Portal</title>'
            . '<link rel="icon" type="image/png" href="/assets/acts-seal.png">'
            . '<link rel="stylesheet" href="/assets/bootstrap.min.css">'
            . '<link rel="stylesheet" href="/assets/app.css">'
            . '</head><body>'
            . '<a class="visually-hidden-focusable" href="#main-content">Skip to main content</a>'
            . '<header class="topbar"><div class="brand-lockup">'
            . '<img src="/assets/acts-seal.png" alt="Asian Christian Technological School and Colleges, Inc. Official Seal" class="brand-seal" width="44" height="44">'
            . '<div><div class="topbar-brand">Asian Christian Technological School and Colleges, Inc.</div>'
            . '<div class="topbar-sub">ACTS Colleges (Est. 2008) — RQAT Compliance Portal</div></div></div>'
            . $userBar . '</header>'
            . $shellBody
            . '<footer class="portal-footer">Asian Christian Technological School and Colleges, Inc. (Est. 2008) &bull; CHED MORPHE &amp; IQAA Compliance Portal</footer>'
            . '<script type="module" src="/assets/app.js"></script>'
            . '</body></html>';
    }

    public static function screenGuide(string $heading, string $whatItDoes, string $nextLabel = '', string $nextUrl = ''): string
    {
        $nextHtml = ($nextLabel !== '' && $nextUrl !== '')
            ? ' <a class="btn btn-sm" href="' . self::e($nextUrl) . '">' . self::e($nextLabel) . ' &rarr;</a>'
            : '';
        return '<div class="screen-guide"><strong>Screen Guide: ' . self::e($heading) . '</strong> '
            . '<span>' . self::e($whatItDoes) . '</span>' . $nextHtml . '</div>';
    }

    public static function caseStepBar(int $applicationId, int $currentStep): string
    {
        $q = $applicationId > 0 ? '?application_id=' . $applicationId : '';
        $steps = [
            1 => ['1. Permits', '/institution'],
            2 => ['2. Program', '/applications'],
            3 => ['3. CHED Checklist', '/instrument' . $q],
            4 => ['4. Numbers', '/calculators' . $q],
            5 => ['5. Files', '/vault'],
            6 => ['6. Approvals', '/workflow' . $q],
            7 => ['7. Fix Findings', '/capa' . $q],
        ];
        $items = '';
        foreach ($steps as $num => [$label, $url]) {
            $cls = $num === $currentStep ? 'case-step case-step-active' : 'case-step';
            $items .= '<a class="' . $cls . '" href="' . self::e($url) . '">' . self::e($label) . '</a>';
        }
        $caseLabel = $applicationId > 0 ? 'Active Case #' . $applicationId : 'Select a Program Case';
        return '<div class="case-bar" aria-label="Case Progress"><span class="case-label">'
            . self::e($caseLabel) . ':</span>' . $items . '</div>';
    }
}
