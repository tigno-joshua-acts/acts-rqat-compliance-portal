<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\ApplicationIntakeService;
use App\Domain\GrRoadmapService;
use App\Security\HttpGuard;

final class RoadmapController
{
    public function __construct(
        private readonly GrRoadmapService $roadmap,
        private readonly ApplicationIntakeService $intake
    ) {
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showWorkspace(array $session, int $applicationId = 0, string $bannerHtml = ''): string
    {
        $apps = $this->intake->listApplicationsWithPayments();
        if ($applicationId <= 0 && $apps !== []) {
            $applicationId = (int) $apps[0]['application_id'];
        }
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $appOptions = '';
        foreach ($apps as $a) {
            $aid = (int) $a['application_id'];
            $sel = $aid === $applicationId ? ' selected' : '';
            $appOptions .= '<option value="' . $aid . '"' . $sel . '>'
                . LayoutView::e('#' . $aid . ' ' . $a['program_code'] . ' (' . $a['stage'] . ')')
                . '</option>';
        }

        $statusHtml = '';
        if ($applicationId > 0) {
            $pre = $this->roadmap->evaluatePreIssuanceGate($applicationId);
            $roll = $this->roadmap->evaluateAnnualRollout($applicationId);
            $gr = $this->roadmap->evaluateGrConversionReadiness($applicationId);
            $cqi = $this->roadmap->evaluateCqiLoop($applicationId);
            $statusHtml = '<ul>'
                . '<li>Pre-Issuance Commitment Gate: ' . ($pre['passed'] ? 'PASS' : 'PENDING (' . $pre['pending_count'] . ')') . '</li>'
                . '<li>Annual Rollout Milestones: ' . ($roll['passed'] ? 'PASS' : 'INCOMPLETE (' . $roll['incomplete_count'] . ')') . '</li>'
                . '<li>GR Conversion Readiness: ' . ($gr['passed'] ? 'READY' : 'DEFICIENT (' . count($gr['deficiencies']) . ')') . '</li>'
                . '<li>CQI Closing-the-Loop: ' . ($cqi['passed'] ? 'PASS' : 'DEFICIENT (' . count($cqi['deficiencies']) . ')') . '</li>'
                . '</ul>';
        }

        $emptyHint = $applicationId <= 0
            ? '<div class="alert alert-warn">No program case found yet. <a href="/applications">Create a Program Application first</a>.</div>'
            : '';
        $body = $bannerHtml
            . LayoutView::screenGuide(
                'Multi-Year GP-to-GR Roadmap',
                'Track Pre-Issuance notarized contracts, annual permit renewal milestones, Year 3/4 Government Recognition thresholds, and CQI loops.',
                'Back to Home Guide',
                '/'
            )
            . LayoutView::caseStepBar($applicationId, 7)
            . $emptyHint
            . '<div class="card"><h1>GP-to-GR Longitudinal Roadmap</h1>'
            . '<form method="get" action="/roadmap" class="inline-form">'
            . '<label for="rm_app_id">Application</label>'
            . '<select id="rm_app_id" name="application_id">' . $appOptions . '</select>'
            . '<button type="submit" class="btn btn-secondary btn-sm">Switch</button>'
            . '</form>'
            . $statusHtml . '</div>'
            . '<div class="card"><h2>Pre-Issuance Commitment Conversion</h2>'
            . '<form method="post" action="/roadmap/pre-issuance" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<div><label for="full_name">Name</label><input id="full_name" name="full_name" type="text" required></div>'
            . '<div><label for="role_label">Role</label><input id="role_label" name="role_label" type="text" required></div>'
            . '<div><label for="commitment_ref">Commitment Ref</label><input id="commitment_ref" name="commitment_ref" type="text" required></div>'
            . '<div><label for="status">Status</label><select id="status" name="status"><option value="PENDING">PENDING</option><option value="CONVERTED">CONVERTED</option></select></div>'
            . '<div><button type="submit" class="btn">Save Conversion</button></div>'
            . '</form></div>'
            . '<div class="card"><h2>GR Checklist &amp; CQI Loop</h2>'
            . '<form method="post" action="/roadmap/gr-cqi" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<div><label for="academic_year">AY</label><input id="academic_year" name="academic_year" type="text" value="2026-2027"></div>'
            . '<div><label for="po_code">PO Code</label><input id="po_code" name="po_code" type="text" value="PO-01"></div>'
            . '<div><label for="research_budget_pct">Research Budget %</label><input id="research_budget_pct" name="research_budget_pct" type="number" step="0.1" value="3.0"></div>'
            . '<div><button type="submit" class="btn">Save GR &amp; CQI</button></div>'
            . '</form></div>';

        return LayoutView::render('GR Roadmap', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handlePreIssuancePost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);

        $this->roadmap->upsertPreIssuanceConversion($appId, $post);
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">Pre-Issuance conversion saved.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleGrCqiPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);

        $this->roadmap->upsertGrChecklist($appId, $post);
        if (!empty($post['po_code']) && !empty($post['academic_year'])) {
            $this->roadmap->addCqiLoopRecord($appId, $post);
        }
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">GR checklist &amp; CQI saved.</div>')];
    }
}
