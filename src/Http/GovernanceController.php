<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\ApplicationIntakeService;
use App\Domain\ComplianceRollupService;
use App\Domain\GDriveSyncService;
use App\Domain\InstitutionGovernanceService;
use App\Domain\RosterRepository;
use App\Security\HttpGuard;
use PDO;
use Throwable;

final class GovernanceController
{
    public function __construct(
        private readonly InstitutionGovernanceService $gov,
        private readonly ApplicationIntakeService $intake,
        private readonly RosterRepository $roster,
        private readonly ?ComplianceRollupService $rollup = null,
        private readonly ?PDO $pdo = null,
        private readonly ?GDriveSyncService $gdrive = null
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
            ? '<span class="badge-ok">Ready (0 Blockers)</span>'
            : '<span class="badge-err">Action Needed (' . count($readiness['blockers']) . ' Blockers)</span>';

        $guide = LayoutView::screenGuide(
            'Sprint Command Center (CHED-NCR Ref. 2026-11-16684)',
            'Track all 140 LTR deliverables toward the January 9, 2027 internal gate and January 27, 2027 CHED hard stop, monitor Two-Folder parity (For Review vs. Finalized PDF), and clear quarantined hygiene defects.',
            'Open 140-Deliverable Workbench',
            '/workbench'
        );

        // V3 140-Deliverable & Mirror Telemetry
        $delivTotal = 0;
        $delivSigned = 0;
        $delivFinalized = 0;
        $delivVerified = 0;
        $mirrorTotal = 0;
        $quarantinedCount = 0;
        $legacyDocCount = 0;
        $picRowsHtml = '';

        if ($this->pdo !== null && $this->pdo->query("SHOW TABLES LIKE 'v3_deliverables'")->fetchColumn() !== false) {
            $counts = $this->pdo->query(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN stage IN ('SIGNED','GDRIVE','COMMITTEE_VERIFIED') THEN 1 ELSE 0 END) AS signed_cnt,
                        SUM(CASE WHEN stage IN ('GDRIVE','COMMITTEE_VERIFIED') THEN 1 ELSE 0 END) AS gdrive_cnt,
                        SUM(CASE WHEN stage = 'COMMITTEE_VERIFIED' THEN 1 ELSE 0 END) AS verified_cnt
                 FROM v3_deliverables"
            )->fetch();
            $delivTotal = (int) ($counts['total'] ?? 0);
            $delivSigned = (int) ($counts['signed_cnt'] ?? 0);
            $delivFinalized = (int) ($counts['gdrive_cnt'] ?? 0);
            $delivVerified = (int) ($counts['verified_cnt'] ?? 0);

            $mCounts = $this->pdo->query(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN hygiene_status = 'QUARANTINED' THEN 1 ELSE 0 END) AS q_cnt,
                        SUM(CASE WHEN hygiene_status = 'LEGACY_DOC_WARNING' THEN 1 ELSE 0 END) AS doc_cnt
                 FROM v3_mirror_files"
            )->fetch();
            $mirrorTotal = (int) ($mCounts['total'] ?? 0);
            $quarantinedCount = (int) ($mCounts['q_cnt'] ?? 0);
            $legacyDocCount = (int) ($mCounts['doc_cnt'] ?? 0);

            $picRows = $this->pdo->query(
                "SELECT d.ltr_code, o.full_name, o.institutional_title,
                        COUNT(*) AS total_items,
                        SUM(CASE WHEN d.stage IN ('GDRIVE','COMMITTEE_VERIFIED') THEN 1 ELSE 0 END) AS finalized_items,
                        SUM(CASE WHEN d.stage = 'COMMITTEE_VERIFIED' THEN 1 ELSE 0 END) AS verified_items
                 FROM v3_deliverables d
                 INNER JOIN officers o ON o.officer_id = d.lead_officer_id
                 GROUP BY d.ltr_code, o.full_name, o.institutional_title
                 ORDER BY d.ltr_code"
            )->fetchAll();
            foreach ($picRows as $pr) {
                $tot = max(1, (int) $pr['total_items']);
                $fin = (int) $pr['finalized_items'];
                $ver = (int) $pr['verified_items'];
                $pct = round(($fin / $tot) * 100, 1);
                $picRowsHtml .= '<tr>'
                    . '<td><code>' . LayoutView::e((string) $pr['ltr_code']) . '</code></td>'
                    . '<td><strong>' . LayoutView::e((string) $pr['full_name']) . '</strong><br><span class="muted">' . LayoutView::e((string) $pr['institutional_title']) . '</span></td>'
                    . '<td>' . $fin . ' / ' . (int) $pr['total_items'] . ' Finalized (' . $ver . ' Verified)<div class="v3-progress"><div class="v3-progress-fill" style="width:' . $pct . '%"></div></div></td>'
                    . '<td><a class="btn btn-sm" href="/workbench?ltr=' . urlencode((string) $pr['ltr_code']) . '">Open Queue</a></td>'
                    . '</tr>';
            }
        }

        $parityPct = $delivTotal > 0 ? round(($delivFinalized / $delivTotal) * 100, 1) : 0.0;
        $driveHealth = $this->gdrive !== null ? $this->gdrive->getHealthStatus() : [
            'configured' => false, 'last_sync_status' => 'NEVER_RUN', 'last_sync_finished_at' => null,
            'synced_files_count' => 0, 'conflicts_count' => 0, 'last_error_message' => '',
        ];
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $jan9Days = max(0, (int) floor((strtotime('2027-01-09 23:59:59 UTC') - time()) / 86400));
        $jan27Days = max(0, (int) floor((strtotime('2027-01-27 23:59:59 UTC') - time()) / 86400));

        $kpiHtml = '<div class="grid-4 mb-3">'
            . '<div class="kpi-tile"><div class="kpi-label">Jan 9 Internal Gate</div><div class="kpi-value">' . $jan9Days . ' Days</div><div class="muted">' . $delivFinalized . ' / ' . $delivTotal . ' Finalized PDF (' . $delivSigned . ' Signed)</div></div>'
            . '<div class="kpi-tile"><div class="kpi-label">Jan 27 CHED Hard Stop</div><div class="kpi-value">' . $jan27Days . ' Days</div><div class="muted">' . $delivVerified . ' / ' . $delivTotal . ' Committee Verified</div></div>'
            . '<div class="kpi-tile"><div class="kpi-label">Two-Folder Parity (For Review &rarr; Finalized)</div><div class="kpi-value">' . $parityPct . '%</div><div class="v3-progress"><div class="v3-progress-fill" style="width:' . $parityPct . '%"></div></div></div>'
            . '<div class="kpi-tile"><div class="kpi-label">1,523-File Hygiene Quarantine</div><div class="kpi-value"><span class="badge-err">' . $quarantinedCount . ' Blocked</span> <span class="badge-warn">' . $legacyDocCount . ' .doc</span></div><div class="muted">' . $mirrorTotal . ' indexed &bull; <a href="/workbench?tab=quarantine">Resolve Quarantine</a></div></div>'
            . '</div>';

        $driveBadge = $driveHealth['configured']
            ? ($driveHealth['last_sync_status'] === 'OK' ? '<span class="badge-ok">Drive Connected</span>' : '<span class="badge-warn">' . LayoutView::e($driveHealth['last_sync_status']) . '</span>')
            : '<span class="badge-warn">Awaiting Service Account Config</span>';
        $driveCard = '<div class="card"><h2>Google Drive Two-Way Sync &amp; 2-Folder Health</h2>'
            . '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2">'
            . '<div>' . $driveBadge . ' &bull; Last Sync: <strong>' . LayoutView::e((string) ($driveHealth['last_sync_finished_at'] ?? 'Not synced yet')) . '</strong> &bull; Synced: ' . $driveHealth['synced_files_count'] . ' &bull; Conflicts: ' . $driveHealth['conflicts_count']
            . ($driveHealth['last_error_message'] !== '' ? '<div class="alert alert-err mt-2">' . LayoutView::e($driveHealth['last_error_message']) . '</div>' : '')
            . '</div>'
            . '<div class="d-flex gap-2 flex-wrap">'
            . '<form method="post" action="/workbench/sync-drive" class="inline-form"><input type="hidden" name="_csrf" value="' . $csrf . '"><button type="submit" class="btn btn-sm">Sync Drive Now</button></form>'
            . '<a class="btn btn-secondary btn-sm" href="/workbench?tab=quarantine">Open Quarantine Queue</a>'
            . '</div></div></div>';

        $portfolios = $this->rollup !== null ? $this->rollup->listPortfolioRollups() : [];
        $progRows = '';
        foreach ($portfolios as $p) {
            $aid = (int) $p['application_id'];
            $pctVal = (float) $p['overall_pct'];
            $a = $p['areas'];
            $permitsCleared = (int) $a['statutory_blockers']['complied'];
            $permitsTotal = (int) $a['statutory_blockers']['total'];
            $progRows .= '<tr>'
                . '<td><strong>' . LayoutView::e((string) $p['program_code']) . '</strong><br><span class="muted">' . LayoutView::e((string) $p['program_title']) . '</span></td>'
                . '<td><span class="badge-neutral">' . LayoutView::e((string) $p['stage']) . '</span></td>'
                . '<td><strong>' . $pctVal . '%</strong><div class="v3-progress"><div class="v3-progress-fill" style="width:' . $pctVal . '%"></div></div></td>'
                . '<td>'
                . '<span class="badge-warn">Permits Cleared ' . $permitsCleared . '/' . $permitsTotal . '</span> '
                . '<span class="badge-neutral">Part I ' . $a['part_1_general']['pct'] . '%</span> '
                . '<span class="badge-neutral">Part II ' . $a['part_2_program']['pct'] . '%</span> '
                . '<span class="badge-neutral">CAPA ' . $a['capa_remediation']['pct'] . '%</span>'
                . '</td>'
                . '<td><a class="btn btn-sm" href="/instrument?application_id=' . $aid . '">Checklist &amp; Numbers</a></td>'
                . '</tr>';
        }

        $tableHtml = $progRows !== ''
            ? '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th scope="col">Program</th><th scope="col">Stage</th><th scope="col">Overall %</th><th scope="col">Per-Area Readiness</th><th scope="col">Actions</th></tr></thead><tbody>' . $progRows . '</tbody></table></div>'
            : '<div class="alert alert-warn">No program applications yet. <a href="/institution">Review Permits &amp; Programs</a>.</div>';

        $picSection = $picRowsHtml !== ''
            ? '<div class="card"><h2>12-PIC Granular Deliverable Progress (ACTS-2026-LTR-001 to LTR-012)</h2>'
              . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th scope="col">Directive</th><th scope="col">Accountable PIC</th><th scope="col">Finalized PDF Progress</th><th scope="col">Action</th></tr></thead><tbody>' . $picRowsHtml . '</tbody></table></div></div>'
            : '';

        $body = $guide
            . '<div class="alert alert-warn d-flex justify-content-between align-items-center flex-wrap gap-2">'
            . '<div><strong>Statutory Permits &amp; Fees Pre-Flight:</strong> ' . $blockerBadge . ' &bull; ' . $holdCount . ' Program(s) on Payment Gate Hold &bull; ' . $activeCount . ' Active Officers</div>'
            . '<a class="btn btn-sm" href="/institution">Resolve Permits &amp; Fees &rarr;</a></div>'
            . $kpiHtml
            . $driveCard
            . '<div class="card"><h2>Program Readiness (BSCS, BSEMC, BSIS)</h2>' . $tableHtml . '</div>'
            . $picSection;
        return LayoutView::render('Sprint Command Center', $body, $session);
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
                ? '<span class="badge-ok">Verified</span>'
                : '<span class="badge-err">Blocker — Action Required</span>';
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
