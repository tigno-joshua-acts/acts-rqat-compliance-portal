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
            $roleTitle = self::e((string) ($session['institutional_title'] ?? 'Compliance Officer'));
            $stepAge = $session['step_up_age_seconds'] ?? null;
            $stepBadge = (is_int($stepAge) && $stepAge >= 0 && $stepAge <= 300)
                ? '<span class="badge-ok">Step-Up Active</span>'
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
            $isSteering = \App\Security\V4Rbac::isSteeringCommittee($session['roles'] ?? []);
            $sidebar = '<aside id="primary-sidebar" class="sidebar" aria-label="Primary">'
                . '<div class="sidebar-group">ACTS RQAT Workspace</div>'
                . $navLink('/', 'Dashboard')
                . $navLink('/tracker', 'Per-Person Tracker')
                . $navLink('/evaluation-tool', 'Evaluation Tool')
                . ($isSteering ? $navLink('/roster', 'Officer Roster') : '')
                . '</aside>';
            $userBar = '<div class="topbar-right">'
                . '<div id="active-viewers-bar" class="active-viewers" data-presence-csrf="' . $csrf . '" aria-label="Active Viewers" aria-live="polite"></div>'
                . $stepBadge
                . '<span class="user-pill">' . $name . ' &bull; ' . $roleTitle . '</span>'
                . '<form method="post" action="/logout" class="inline-form">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<button type="submit" class="logout-btn">Logout</button>'
                . '</form></div>';
        } else {
            $userBar = '<div class="topbar-right"><span class="user-pill">CHED GP Compliance Workspace</span></div>';
        }

        $bodyCls = $session !== null ? '' : ' class="auth-page"';
        $navToggle = $session !== null
            ? '<button type="button" class="nav-toggle-btn" id="nav-toggle" aria-expanded="false" aria-controls="primary-sidebar">Menu</button>'
            : '';
        $footerHtml = '<footer class="portal-footer">'
            . '<span>Asian Christian Technological School and Colleges, Inc. (Est. 2008) &bull; CHED-NCR Ref. No. 2026-11-16684</span>'
            . '<span>Asia/Manila &bull; Jan 9 Internal Gate &bull; Jan 27, 2027 CHED Hard-Stop</span>'
            . '</footer>';

        $shellBody = $session !== null
            ? '<div class="app-shell">' . $sidebar . '<div class="main-wrap"><main id="main-content" class="main-content" tabindex="-1">' . $bodyHtml . '</main>' . $footerHtml . '</div></div>'
            : '<main id="main-content" class="auth-main">' . $bodyHtml . '</main>' . $footerHtml;

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e($title) . ' — ACTS Colleges RQAT Compliance Portal</title>'
            . '<link rel="icon" type="image/png" href="/assets/acts-seal.png">'
            . '<link rel="stylesheet" href="/assets/bootstrap.min.css">'
            . '<link rel="stylesheet" href="/assets/app.css">'
            . '</head><body' . $bodyCls . '>'
            . '<a class="visually-hidden-focusable" href="#main-content">Skip to main content</a>'
            . '<header class="topbar"><div class="brand-lockup">' . $navToggle
            . '<img src="/assets/acts-seal.png" alt="Asian Christian Technological School and Colleges, Inc. Official Seal" class="brand-seal" width="40" height="40">'
            . '<div><div class="brand-title">ACTS Colleges RQAT Portal</div>'
            . '<div class="brand-sub">Asian Christian Technological School and Colleges, Inc. (Est. 2008) &bull; BSCS, BSEMC &amp; BSIS</div></div></div>'
            . $userBar . '</header>'
            . $shellBody
            . '<script type="module" src="/assets/app.js"></script>'
            . '</body></html>';
    }

    public static function v4GuideBanner(string $why, string $what, string $how): string
    {
        return '<section class="ux-guide-banner" aria-label="Quick Guide">'
            . '<div class="ux-guide-col"><span class="ux-guide-lbl">Why you&#39;re here</span><span class="ux-guide-txt">' . self::e($why) . '</span></div>'
            . '<div class="ux-guide-col"><span class="ux-guide-lbl">What you can do</span><span class="ux-guide-txt">' . self::e($what) . '</span></div>'
            . '<div class="ux-guide-col"><span class="ux-guide-lbl">How it works (1-2-3)</span><span class="ux-guide-txt">' . self::e($how) . '</span></div>'
            . '</section>';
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

    public static function personChip(string $fullName, string $subtitle = ''): string
    {
        $clean = trim($fullName);
        if ($clean === '') {
            $clean = 'Unassigned';
        }
        $initials = '';
        if (str_contains($clean, ',')) {
            [$last, $first] = array_pad(explode(',', $clean, 2), 2, '');
            $initials = strtoupper(substr(trim($first), 0, 1) . substr(trim($last), 0, 1));
        } else {
            $parts = preg_split('/\s+/', $clean) ?: [];
            $initials = strtoupper(substr((string) ($parts[0] ?? 'U'), 0, 1) . substr((string) ($parts[1] ?? ''), 0, 1));
        }
        $subHtml = $subtitle !== '' ? '<div class="muted-sm">' . self::e($subtitle) . '</div>' : '';
        return '<div class="person-chip"><span class="person-avatar" aria-hidden="true">' . self::e($initials) . '</span>'
            . '<div class="person-meta"><strong class="person-name">' . self::e($clean) . '</strong>' . $subHtml . '</div></div>';
    }
}
