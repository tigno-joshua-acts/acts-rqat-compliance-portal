<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\ApplicationIntakeService;
use App\Domain\ComplianceRollupService;
use App\Domain\InstitutionGovernanceService;
use App\Domain\RosterRepository;
use App\Security\HttpGuard;
use Throwable;

final class GovernanceController
{
    public function __construct(
        private readonly InstitutionGovernanceService $gov,
        private readonly ApplicationIntakeService $intake,
        private readonly RosterRepository $roster,
        private readonly ?ComplianceRollupService $rollup = null
    ) {
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showOverview(array $session): string
    {
        $readiness = $this->gov->evaluateReadiness();
        $officers = $this->roster->listOfficersWithRoles();
        $apps = $this->intake->listApplicationsWithPayments();

        $activeCount = 0;
        foreach ($officers as $o) {
            if ($o['is_active']) {
                $activeCount++;
            }
        }
        $holdCount = 0;
        foreach ($apps as $a) {
            if ($a['gate4_payment_hold']) {
                $holdCount++;
            }
        }

        $firstAppId = $apps !== [] ? (int) $apps[0]['application_id'] : 0;
        $q = $firstAppId > 0 ? '?application_id=' . $firstAppId : '';

        $blockerBadge = $readiness['ready']
            ? '<span class="badge badge-ok">Ready (0 Blockers)</span>'
            : '<span class="badge badge-err">Action Needed (' . count($readiness['blockers']) . ' Blockers)</span>';

        $guide = LayoutView::screenGuide(
            'Compliance Journey Home',
            'Follow Steps 1 to 7 below in order, or click any step for your assigned committee task.',
            $readiness['ready'] ? ($firstAppId > 0 ? 'Continue to Step 3: CHED Checklist' : 'Start Step 2: Add a Program') : 'Start Step 1: School Permits',
            $readiness['ready'] ? ($firstAppId > 0 ? '/instrument' . $q : '/applications') : '/institution'
        );

        $stepsHtml = '<div class="card"><h2>Step-by-Step Case Guide</h2>'
            . '<div class="step-row"><div><strong>Step 1: Verify School Permits &amp; President Signatory</strong><br><span class="muted">Confirm SEC registration, lease/title, occupancy permit, and authorized signatory.</span></div><div>' . $blockerBadge . ' <a class="btn btn-sm" href="/institution">Open Step 1</a></div></div>'
            . '<div class="step-row"><div><strong>Step 2: Register Program Applications &amp; CHED Fees</strong><br><span class="muted">Add or review BSCS, BSEMC, and BSIS programs and Official Receipts.</span></div><div><span class="badge badge-neutral">' . count($apps) . ' Program(s)</span> <a class="btn btn-sm" href="/applications">Open Step 2</a></div></div>'
            . '<div class="step-row"><div><strong>Step 3: Complete CHED Evaluation Checklist (Part I &amp; II)</strong><br><span class="muted">Link Google Drive evidence and mark each CHED requirement as Complied or Needs Fix.</span></div><div><a class="btn btn-sm" href="/instrument' . LayoutView::e($q) . '">Open Step 3</a></div></div>'
            . '<div class="step-row"><div><strong>Step 4: Check Faculty, Curriculum &amp; Library Numbers</strong><br><span class="muted">Verify Dean/Chair qualifications, faculty ratios, 24u/30h loads, and CMO 22 library counts.</span></div><div><a class="btn btn-sm" href="/calculators' . LayoutView::e($q) . '">Open Step 4</a></div></div>'
            . '<div class="step-row"><div><strong>Step 5: Generate &amp; Audit Controlled Files</strong><br><span class="muted">Create official ACTS letterhead/manual files, run hygiene checks, and lock final PDFs.</span></div><div><a class="btn btn-sm" href="/vault">Open Step 5</a></div></div>'
            . '<div class="step-row"><div><strong>Step 6: Run 5-Gate Committee Approvals &amp; BOT Batch</strong><br><span class="muted">Route documents for independent review without self-review conflicts.</span></div><div><a class="btn btn-sm" href="/workflow' . LayoutView::e($q) . '">Open Step 6</a></div></div>'
            . '<div class="step-row"><div><strong>Step 7: Fix CHED Findings &amp; Export Resubmission Packet</strong><br><span class="muted">Track per-person checklists, run Mock Walkthrough, and sign Gate C before export.</span></div><div><a class="btn btn-sm" href="/capa' . LayoutView::e($q) . '">Open Step 7</a></div></div>'
            . '</div>';

        $portfolios = $this->rollup !== null ? $this->rollup->listPortfolioRollups() : [];
        $avgPct = 0.0;
        $openCapa = 0;
        $progRows = '';
        foreach ($portfolios as $p) {
            $avgPct += (float) $p['overall_pct'];
            $openCapa += ((int) $p['areas']['capa_remediation']['total'] - (int) $p['areas']['capa_remediation']['complied']);
            $aid = (int) $p['application_id'];
            $pctVal = (float) $p['overall_pct'];
            $a = $p['areas'];
            $progRows .= '<tr>'
                . '<td><strong>' . LayoutView::e((string) $p['program_code']) . '</strong><br><span class="muted">' . LayoutView::e((string) $p['program_title']) . '</span></td>'
                . '<td><span class="badge badge-neutral">' . LayoutView::e((string) $p['stage']) . '</span></td>'
                . '<td><strong>' . $pctVal . '%</strong><br><progress class="w-100" value="' . $pctVal . '" max="100"></progress></td>'
                . '<td>'
                . '<span class="badge badge-neutral">Blockers ' . $a['statutory_blockers']['pct'] . '%</span> '
                . '<span class="badge badge-neutral">Part I ' . $a['part_1_general']['pct'] . '%</span> '
                . '<span class="badge badge-neutral">Part II ' . $a['part_2_program']['pct'] . '%</span> '
                . '<span class="badge badge-neutral">CAPA ' . $a['capa_remediation']['pct'] . '%</span>'
                . '</td>'
                . '<td>'
                . '<a class="btn btn-sm" href="/instrument?application_id=' . $aid . '">Evaluation Grid</a> '
                . '<a class="btn btn-secondary btn-sm" href="/capa?application_id=' . $aid . '">CAPA</a>'
                . '</td></tr>';
        }
        if ($portfolios !== []) {
            $avgPct = round($avgPct / count($portfolios), 1);
        }

        $kpiHtml = '<div class="grid-3 mb-3">'
            . '<div class="kpi-tile"><div class="kpi-label">Active GP / GR Programs</div><div class="kpi-value">' . count($apps) . '</div><div class="muted">' . $activeCount . ' Active Officers</div></div>'
            . '<div class="kpi-tile"><div class="kpi-label">Portfolio Readiness Average</div><div class="kpi-value">' . $avgPct . '%</div><div class="muted">' . $openCapa . ' Open CAPA Findings</div></div>'
            . '<div class="kpi-tile"><div class="kpi-label">Institutional Permits</div><div class="kpi-value">' . $blockerBadge . '</div><div><a href="/institution">Review Permits &amp; Signatory</a></div></div>'
            . '</div>';

        $tableHtml = $progRows !== ''
            ? '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Program</th><th>Stage</th><th>Overall %</th><th>Per-Area Compliance %</th><th>Actions</th></tr></thead><tbody>' . $progRows . '</tbody></table></div>'
            : '<div class="alert alert-warn">No program applications yet. <a href="/applications">Create a Program Application</a> to begin tracking.</div>';

        $body = '<div class="card"><h1>GP &amp; GR Compliance Progress Dashboard</h1>'
            . '<p class="muted">Live item-weighted compliance across all active Government Permit (GP) and Government Recognition (GR) applications.</p>'
            . $kpiHtml . $tableHtml . '</div>';
        return LayoutView::render('GP / GR Dashboard', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showInstitution(array $session, string $bannerHtml = ''): string
    {
        $profile = $this->gov->getProfile();
        $permits = $this->gov->listPermits((int) $profile['institution_id']);
        $readiness = $this->gov->evaluateReadiness();
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $blockerList = '';
        foreach ($readiness['blockers'] as $b) {
            $blockerList .= '<li><strong>' . LayoutView::e($b['code']) . ':</strong> ' . LayoutView::e($b['message']) . '</li>';
        }
        $readinessHtml = $readiness['ready']
            ? '<div class="alert alert-ok">All statutory permits and BOT President signatory are verified.</div>'
            : '<div class="alert alert-err"><strong>Active Statutory Blockers:</strong><ul>' . $blockerList . '</ul></div>';

        $permitRows = '';
        foreach ($permits as $p) {
            $badge = $p['status'] === 'VERIFIED'
                ? '<span class="badge badge-ok">VERIFIED</span>'
                : '<span class="badge badge-err">STATUTORY_BLOCKER</span>';
            $permitRows .= '<tr><td><strong>' . LayoutView::e((string) $p['permit_type']) . '</strong></td>'
                . '<td>' . LayoutView::e((string) $p['reference_no']) . '</td>'
                . '<td>' . ((int) $p['is_provisional'] === 1 ? 'Provisional (Blocked)' : 'Official') . '</td>'
                . '<td>' . LayoutView::e((string) ($p['expiry_date'] ?? 'N/A')) . '</td>'
                . '<td>' . $badge . '</td></tr>';
        }

        $body = $bannerHtml
            . LayoutView::screenGuide(
                'Step 1 — School Permits & President Signatory',
                'Confirm your SEC registration, campus lease/title, LGU Certificate of Occupancy, and authorized signatory before filing.',
                'Next Step: Programs & Fees',
                '/applications'
            )
            . LayoutView::caseStepBar(0, 1)
            . $readinessHtml
            . '<div class="card"><h1>Statutory Profile &amp; Authorized President Signatory</h1>'
            . '<form method="post" action="/institution/profile">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div class="grid-2">'
            . '<div><label for="sec_reg_no">SEC Registration No.</label><input id="sec_reg_no" name="sec_reg_no" type="text" value="' . LayoutView::e((string) $profile['sec_reg_no']) . '">'
            . '<label><input type="checkbox" name="sec_purpose_verified" value="1"' . ((int) $profile['sec_purpose_verified'] === 1 ? ' checked' : '') . '> Tertiary Education Primary Purpose Verified</label>'
            . '<label for="campus_tenure_type">Campus Tenure</label><select id="campus_tenure_type" name="campus_tenure_type">'
            . '<option value="TCT"' . ($profile['campus_tenure_type'] === 'TCT' ? ' selected' : '') . '>TCT (Owned)</option>'
            . '<option value="LEASE_5YR"' . ($profile['campus_tenure_type'] === 'LEASE_5YR' ? ' selected' : '') . '>Registered Lease (&gt;= 5 Years)</option>'
            . '</select></div>'
            . '<div><label for="authorized_president_signatory">BOT-Certified President Signatory</label><input id="authorized_president_signatory" name="authorized_president_signatory" type="text" value="' . LayoutView::e((string) $profile['authorized_president_signatory']) . '">'
            . '<label for="board_sec_cert_ref">Board Secretary Certificate Ref</label><input id="board_sec_cert_ref" name="board_sec_cert_ref" type="text" value="' . LayoutView::e((string) $profile['board_sec_cert_ref']) . '">'
            . '<label for="lease_expiry">Lease Expiry (if leased)</label><input id="lease_expiry" name="lease_expiry" type="date" value="' . LayoutView::e((string) ($profile['lease_expiry'] ?? '')) . '">'
            . '</div></div>'
            . '<input type="hidden" name="educational_occupancy_cert_no" value="' . LayoutView::e((string) $profile['educational_occupancy_cert_no']) . '">'
            . '<button class="btn" type="submit">Save Profile &amp; Signatory</button></form></div>'
            . '<div class="card"><h2>Statutory Permits</h2>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Permit</th><th>Reference</th><th>Classification</th><th>Expiry</th><th>Status</th></tr></thead><tbody>' . $permitRows . '</tbody></table></div>'
            . '<form method="post" action="/institution/permit" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div><label for="permit_type">Permit Type</label><select id="permit_type" name="permit_type">'
            . '<option value="SEC">SEC</option><option value="TCT_OR_LEASE">TCT_OR_LEASE</option>'
            . '<option value="LGU_EDUC_OCCUPANCY">LGU_EDUC_OCCUPANCY</option><option value="FSIC">FSIC</option><option value="SANITARY">SANITARY</option></select></div>'
            . '<div><label for="reference_no">Reference No.</label><input id="reference_no" name="reference_no" type="text" required></div>'
            . '<div><label for="expiry_date">Expiry Date</label><input id="expiry_date" name="expiry_date" type="date"></div>'
            . '<div><label><input type="checkbox" name="is_provisional" value="1"> Provisional Letter (Blocked)</label></div>'
            . '<div><label for="notes">Notes</label><input id="notes" name="notes" type="text"></div>'
            . '<div><button class="btn" type="submit">Update Permit</button></div>'
            . '</form></div>';

        return LayoutView::render('Statutory Profile', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleProfilePost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'MIS_ADMIN', 'PRESIDENT_BOT');
        HttpGuard::requireFreshStepUp($session, 300);

        $profile = $this->gov->getProfile();
        $this->gov->updateProfile(
            (int) $profile['institution_id'],
            (string) ($post['sec_reg_no'] ?? ''),
            isset($post['sec_purpose_verified']),
            (string) ($post['campus_tenure_type'] ?? 'TCT'),
            isset($post['lease_expiry']) ? (string) $post['lease_expiry'] : null,
            (string) ($post['educational_occupancy_cert_no'] ?? ''),
            (string) ($post['authorized_president_signatory'] ?? ''),
            (string) ($post['board_sec_cert_ref'] ?? '')
        );
        return ['status' => 200, 'html' => $this->showInstitution($session, '<div class="alert alert-ok">Institutional profile updated.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handlePermitPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'LINE_VP', 'SECRETARIAT', 'MIS_ADMIN');

        $profile = $this->gov->getProfile();
        $status = $this->gov->upsertPermit(
            (int) $profile['institution_id'],
            (string) ($post['permit_type'] ?? ''),
            (string) ($post['reference_no'] ?? ''),
            isset($post['is_provisional']),
            isset($post['issued_date']) ? (string) $post['issued_date'] : null,
            isset($post['expiry_date']) ? (string) $post['expiry_date'] : null,
            (string) ($post['notes'] ?? '')
        );
        $cls = $status === 'VERIFIED' ? 'alert-ok' : 'alert-err';
        return ['status' => 200, 'html' => $this->showInstitution($session, '<div class="alert ' . $cls . '">Permit saved with status: ' . LayoutView::e($status) . '</div>')];
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showApplications(array $session, string $bannerHtml = ''): string
    {
        $apps = $this->intake->listApplicationsWithPayments();
        $institutes = $this->roster->listInstitutes();
        $catalog = $this->intake->loadPsgCatalog();
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $instOptions = '';
        foreach ($institutes as $inst) {
            $instOptions .= '<option value="' . (int) $inst['institute_id'] . '">' . LayoutView::e((string) $inst['code']) . '</option>';
        }
        $progOptions = '';
        foreach ($catalog as $code => $info) {
            $progOptions .= '<option value="' . LayoutView::e((string) $code) . '">' . LayoutView::e((string) $code . ' — ' . (string) $info['title']) . '</option>';
        }

        $rowsHtml = '';
        foreach ($apps as $a) {
            $holdBadge = $a['gate4_payment_hold']
                ? '<span class="badge badge-warn">Payment Gate Hold</span>'
                : '<span class="badge badge-ok">Fees &amp; Bond Verified</span>';
            $rowsHtml .= '<tr><td><strong>' . LayoutView::e((string) $a['program_code']) . '</strong><br><span class="muted">' . LayoutView::e((string) $a['cmo_basis']) . '</span></td>'
                . '<td>' . LayoutView::e((string) $a['stage']) . '</td>'
                . '<td>' . LayoutView::e((string) $a['modality']) . ' (' . (int) $a['online_ratio'] . '% online)</td>'
                . '<td>' . LayoutView::e((string) ($a['lead_program_code'] ?? 'Lead / Standalone')) . '</td>'
                . '<td>' . $holdBadge . '</td></tr>';
        }

        $firstAppId = $apps !== [] ? (int) $apps[0]['application_id'] : 0;
        $body = $bannerHtml
            . LayoutView::screenGuide(
                'Step 2 — Program Applications & CHED Fees',
                'Review your BSCS, BSEMC, and BSIS program applications, delivery modality, and Official Receipt payment status.',
                'Next Step: CHED Checklist',
                '/instrument' . ($firstAppId > 0 ? '?application_id=' . $firstAppId : '')
            )
            . LayoutView::caseStepBar($firstAppId, 2)
            . '<div class="card"><h1>Program Applications, Modality Guardrails &amp; CHED Fees</h1>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Program</th><th>Stage</th><th>Modality</th><th>Part I Inheritance</th><th>Gate 4 Fee Status</th></tr></thead><tbody>' . $rowsHtml . '</tbody></table></div></div>'
            . '<div class="card"><h2>Create Program Application</h2>'
            . '<form method="post" action="/applications" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div><label for="institute_id">Institute</label><select id="institute_id" name="institute_id">' . $instOptions . '</select></div>'
            . '<div><label for="program_code">Program</label><select id="program_code" name="program_code">' . $progOptions . '</select></div>'
            . '<div><label for="stage">Stage</label><select id="stage" name="stage"><option value="GP">GP</option><option value="PRE_ISSUANCE">PRE_ISSUANCE</option><option value="RENEWAL">RENEWAL</option><option value="GR">GR</option></select></div>'
            . '<div><label for="modality">Modality</label><select id="modality" name="modality"><option value="ONSITE">ONSITE</option><option value="BLENDED">BLENDED</option><option value="ODEL">ODEL</option></select></div>'
            . '<div><label for="online_ratio">Online % (0-100)</label><input id="online_ratio" name="online_ratio" type="number" min="0" max="100" value="0"></div>'
            . '<div><label><input type="checkbox" name="lab_shop_ojt_onsite" value="1" checked> Lab/Shop/OJT Onsite</label>'
            . '<label><input type="checkbox" name="has_existing_residential_gr_or_copc" value="1"> Existing Residential GR/COPC</label></div>'
            . '<div><button class="btn" type="submit">Create Application</button></div>'
            . '</form></div>';

        return LayoutView::render('Applications & Fees', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleCreateApplication(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'MIS_ADMIN');
        $actorId = HttpGuard::authenticatedOfficerId($session);

        $profile = $this->gov->getProfile();
        try {
            $res = $this->intake->createApplication((int) $profile['institution_id'], [
                'institute_id' => (int) ($post['institute_id'] ?? 0),
                'program_code' => (string) ($post['program_code'] ?? ''),
                'stage' => (string) ($post['stage'] ?? 'GP'),
                'modality' => (string) ($post['modality'] ?? 'ONSITE'),
                'online_ratio' => (int) ($post['online_ratio'] ?? 0),
                'lab_shop_ojt_onsite' => isset($post['lab_shop_ojt_onsite']),
                'has_existing_residential_gr_or_copc' => isset($post['has_existing_residential_gr_or_copc']),
                'chedro_notice_date' => $post['chedro_notice_date'] ?? null,
                'target_opening_date' => $post['target_opening_date'] ?? null,
                'lead_application_id' => $post['lead_application_id'] ?? null,
            ], $actorId);
            $warn = $res['warnings'] !== [] ? ' (' . implode('; ', $res['warnings']) . ')' : '';
            return ['status' => 200, 'html' => $this->showApplications($session, '<div class="alert alert-ok">Application #' . $res['application_id'] . ' created' . LayoutView::e($warn) . '</div>')];
        } catch (Throwable $e) {
            return ['status' => 422, 'html' => $this->showApplications($session, '<div class="alert alert-err">' . LayoutView::e($e->getMessage()) . '</div>')];
        }
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handlePaymentPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'LINE_VP', 'SECRETARIAT', 'MIS_ADMIN');

        $this->intake->recordPaymentVerification(
            (int) ($post['application_id'] ?? 0),
            (string) ($post['fee_type'] ?? ''),
            (string) ($post['or_number'] ?? ''),
            (string) ($post['chedro_confirmation_ref'] ?? ''),
            isset($post['paid_date']) ? (string) $post['paid_date'] : null,
            isset($post['verified'])
        );
        return ['status' => 200, 'html' => $this->showApplications($session, '<div class="alert alert-ok">Payment/bond verification updated.</div>')];
    }
}
