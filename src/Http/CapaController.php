<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\ApplicationIntakeService;
use App\Domain\CapaResubmissionService;
use App\Security\HttpGuard;
use RuntimeException;

final class CapaController
{
    public function __construct(
        private readonly CapaResubmissionService $capa,
        private readonly ApplicationIntakeService $intake
    ) {
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showWorkspace(array $session, int $applicationId = 0, int $evaluationId = 0, string $bannerHtml = ''): string
    {
        $apps = $this->intake->listApplicationsWithPayments();
        if ($applicationId <= 0 && $apps !== []) {
            $applicationId = (int) $apps[0]['application_id'];
        }
        $csrf = LayoutView::e((string) $session['csrf_token']);
        $officerId = (int) ($session['officer_id'] ?? 0);

        $appOptions = '';
        foreach ($apps as $a) {
            $aid = (int) $a['application_id'];
            $sel = $aid === $applicationId ? ' selected' : '';
            $appOptions .= '<option value="' . $aid . '"' . $sel . '>'
                . LayoutView::e('#' . $aid . ' ' . $a['program_code'] . ' (' . $a['stage'] . ')')
                . '</option>';
        }

        $evals = $applicationId > 0 ? $this->capa->listEvaluations($applicationId) : [];
        if ($evaluationId <= 0 && $evals !== []) {
            $evaluationId = (int) $evals[0]['evaluation_id'];
        }

        $evalRowsHtml = '';
        foreach ($evals as $ev) {
            $evalRowsHtml .= '<li><strong>' . LayoutView::e((string) $ev['ched_reference_no']) . '</strong> — '
                . LayoutView::e((string) $ev['overall_action']) . ' (' . LayoutView::e((string) $ev['evaluation_date']) . ')</li>';
        }

        $findings = $evaluationId > 0 ? $this->capa->listFindings($evaluationId) : [];
        $findingRowsHtml = '';
        foreach ($findings as $f) {
            $findingRowsHtml .= '<tr>'
                . '<td>' . LayoutView::e((string) $f['finding_code']) . '</td>'
                . '<td>' . LayoutView::e((string) $f['instrument_part'] . ' / ' . $f['page_citation']) . '</td>'
                . '<td>' . LayoutView::e((string) $f['directive_ref']) . '</td>'
                . '<td>' . LayoutView::e((string) $f['draft_status'] . ' -> ' . $f['signed_status'] . ' -> ' . $f['gdrive_status']) . '</td>'
                . '<td>' . LayoutView::e((string) $f['mock_status']) . '</td>'
                . '</tr>';
        }

        $hygieneSummary = '';
        if ($evaluationId > 0) {
            $hygiene = $this->capa->evaluateStagingHygiene($evaluationId);
            $hygieneSummary = '<p><strong>Staging Hygiene:</strong> ' . ($hygiene['passed'] ? 'PASS' : 'ISSUES (' . count($hygiene['issues']) . ')') . '</p>';
        }

        $emptyHint = $applicationId <= 0
            ? '<div class="alert alert-warn">No program case found yet. <a href="/applications">Create a Program Application first</a>.</div>'
            : '';
        $body = $bannerHtml
            . LayoutView::screenGuide(
                'Step 7 — Fix CHED Findings & Export Packet',
                'Log CHED-NCR findings, assign Lead PIC tasks, verify Google Drive Viewer links, run the Mock Walkthrough, and sign Gate C before exporting.',
                'View Multi-Year GR Roadmap',
                '/roadmap' . ($applicationId > 0 ? '?application_id=' . $applicationId : '')
            )
            . LayoutView::caseStepBar($applicationId, 7)
            . $emptyHint
            . '<div class="card"><h1>Post-RQAT CAPA &amp; Gate C Resubmission</h1>'
            . '<form method="get" action="/capa" class="inline-form">'
            . '<label for="capa_app_id">Application</label>'
            . '<select id="capa_app_id" name="application_id">' . $appOptions . '</select>'
            . '<button type="submit" class="btn btn-secondary btn-sm">Switch</button>'
            . '</form>'
            . ($evalRowsHtml !== '' ? '<ul>' . $evalRowsHtml . '</ul>' : '<p>No RQAT evaluations logged yet.</p>')
            . $hygieneSummary
            . '</div>'
            . '<div class="card"><h2>1. Ingest RQAT Evaluation</h2>'
            . '<form method="post" action="/capa/evaluations" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<div><label for="ched_reference_no">CHED Reference No.</label><input id="ched_reference_no" name="ched_reference_no" type="text" placeholder="e.g. CHED-NCR-2026-IP-BSCS" required></div>'
            . '<div><label for="evaluation_date">Evaluation Date</label><input id="evaluation_date" name="evaluation_date" type="date" required></div>'
            . '<div><label for="evaluators_list">Evaluators</label><input id="evaluators_list" name="evaluators_list" type="text" placeholder="e.g. Dr. A. Caballero; Dr. R. Tadeo" required></div>'
            . '<div><label for="overall_action">CHED Action</label><select id="overall_action" name="overall_action"><option value="HELD_IN_ABEYANCE">Held for Corrections (HELD_IN_ABEYANCE)</option><option value="FOR_COMPLIANCE">For Compliance (FOR_COMPLIANCE)</option><option value="RECOMMENDED">Recommended for Approval (RECOMMENDED)</option></select></div>'
            . '<div><label for="ched_errata_notes">CHED Errata Notes</label><input id="ched_errata_notes" name="ched_errata_notes" type="text" placeholder="e.g. Page 71 typo: BSIS instead of BSCS"></div>'
            . '<div><button type="submit" class="btn">Ingest Evaluation</button></div>'
            . '</form></div>'
            . '<div class="card"><h2>2. Atomic CAPA Finding &amp; Staging</h2>'
            . '<form method="post" action="/capa/findings" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<input type="hidden" name="evaluation_id" value="' . $evaluationId . '">'
            . '<input type="hidden" name="lead_pic_officer_id" value="' . $officerId . '">'
            . '<div><label for="finding_code">Finding Code</label><input id="finding_code" name="finding_code" type="text" value="F-01" required></div>'
            . '<div><label for="instrument_part">Part</label><select id="instrument_part" name="instrument_part"><option value="PART_I">PART_I</option><option value="PART_II">PART_II</option></select></div>'
            . '<div><label for="page_citation">Page Citation</label><input id="page_citation" name="page_citation" type="text" placeholder="e.g. Part II p. 47" required></div>'
            . '<div><label for="instrument_row_ref">Instrument Row</label><input id="instrument_row_ref" name="instrument_row_ref" type="text" placeholder="e.g. II.F IPR Policy" required></div>'
            . '<div><label for="rqat_remark">RQAT Remark</label><input id="rqat_remark" name="rqat_remark" type="text" placeholder="Copy exact CHED evaluator remark" required></div>'
            . '<div><label for="atomic_deliverable">Deliverable</label><input id="atomic_deliverable" name="atomic_deliverable" type="text" placeholder="Exact file or action needed" required></div>'
            . '<div><label for="target_date">Target Date</label><input id="target_date" name="target_date" type="date" required></div>'
            . '<div><label for="directive_ref">Directive Ref</label><input id="directive_ref" name="directive_ref" type="text" value="ACTS-2026-LTR-001" required></div>'
            . '<div><label for="staged_file_path">Staged File Path</label><input id="staged_file_path" name="staged_file_path" type="text" placeholder="e.g. C:\\2026RQAT\\staged\\F-01.pdf"></div>'
            . '<div><label for="gdrive_url">Google Drive URL</label><input id="gdrive_url" name="gdrive_url" type="url" placeholder="https://drive.google.com/..."></div>'
            . '<div><label><input type="checkbox" name="viewer_access_verified" value="1"> Viewer Verified</label></div>'
            . '<div><label for="mock_status">Mock Status</label><select id="mock_status" name="mock_status"><option value="PENDING">Not Checked (PENDING)</option><option value="COMPLIED">Complied / Ready (COMPLIED)</option><option value="NOT_COMPLIED">Needs Fix (NOT_COMPLIED)</option></select></div>'
            . '<div><button type="submit" class="btn">Add CAPA Finding</button></div>'
            . '</form>'
            . ($findingRowsHtml !== '' ? '<div class="table-responsive mt-3"><table class="table table-sm table-hover align-middle"><thead><tr><th>Code</th><th>Citation</th><th>Directive</th><th>Lifecycle</th><th>Mock</th></tr></thead><tbody>' . $findingRowsHtml . '</tbody></table></div>' : '')
            . '</div>'
            . '<div class="card"><h2>3. Gate C Hardening &amp; Packet Export</h2>'
            . '<form method="post" action="/capa/gate-c" class="inline-form">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<input type="hidden" name="evaluation_id" value="' . $evaluationId . '">'
            . '<button type="submit" class="btn">Sign Gate C Hardening Report</button>'
            . '</form></div>';

        return LayoutView::render('CAPA & Gate C', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $post
     * @return array{status: int, html: string}
     */
    public function handleEvaluationPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);
        $post['created_by'] = (int) ($session['officer_id'] ?? 0);

        $evalId = $this->capa->ingestEvaluation($appId, $post);
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, $evalId, '<div class="alert alert-ok">RQAT evaluation ingested.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $post
     * @return array{status: int, html: string}
     */
    public function handleFindingPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);
        $evalId = (int) ($post['evaluation_id'] ?? 0);
        if ((int) ($post['lead_pic_officer_id'] ?? 0) <= 0) {
            $post['lead_pic_officer_id'] = (int) ($session['officer_id'] ?? 0);
        }

        $findingId = $this->capa->addFinding($evalId, $appId, $post);
        $mockStatus = strtoupper(trim((string) ($post['mock_status'] ?? 'PENDING')));
        if ($mockStatus !== 'PENDING') {
            $this->capa->recordMockWalkthrough($findingId, $mockStatus, (string) ($post['mock_remarks'] ?? ''));
        }
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, $evalId, '<div class="alert alert-ok">CAPA finding recorded.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $post
     * @return array{status: int, html: string}
     */
    public function handleGateCPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);
        $evalId = (int) ($post['evaluation_id'] ?? 0);
        $officerId = (int) ($session['officer_id'] ?? 0);

        $gate = $this->capa->signGateCHardening($appId, $evalId, $officerId);
        $banner = '<div class="alert alert-ok">Gate C Hardening status: ' . LayoutView::e((string) $gate['status']) . '</div>';
        if ($gate['status'] === 'SIGNED_READY') {
            try {
                $packet = $this->capa->exportResubmissionPacket($appId, $evalId);
                $banner .= '<div class="card"><h3>Exported Resubmission Packet</h3><pre>'
                    . LayoutView::e($packet['cover_letter'] . "\n\n" . $packet['omnibus_affidavit'])
                    . '</pre></div>';
            } catch (RuntimeException $e) {
                $banner = '<div class="alert alert-err">' . LayoutView::e($e->getMessage()) . '</div>';
            }
        }
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, $evalId, $banner)];
    }
}
