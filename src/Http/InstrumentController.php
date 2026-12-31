<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\ApplicationIntakeService;
use App\Domain\ComplianceRollupService;
use App\Domain\InstrumentEngineService;
use App\Domain\InstrumentXlsxExporter;
use App\Domain\PsgCatalogService;
use App\Security\HttpGuard;

final class InstrumentController
{
    public function __construct(
        private readonly InstrumentEngineService $engine,
        private readonly PsgCatalogService $catalog,
        private readonly ApplicationIntakeService $intake,
        private readonly ?ComplianceRollupService $rollup = null,
        private readonly ?InstrumentXlsxExporter $exporter = null
    ) {
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showInstrument(array $session, int $applicationId = 0, string $bannerHtml = ''): string
    {
        $apps = $this->intake->listApplicationsWithPayments();
        if ($apps === []) {
            $body = $bannerHtml . '<div class="card"><h1>CHED Evaluation Instrument (Part I &amp; Part II)</h1>'
                . '<p>No program applications exist yet. <a href="/applications">Create an application</a> first.</p></div>';
            return LayoutView::render('CHED Instrument', $body, $session);
        }

        $selectedId = $applicationId > 0 ? $applicationId : (int) $apps[0]['application_id'];
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $appOptions = '';
        $leadOptions = '<option value="">None (Standalone / Lead)</option>';
        foreach ($apps as $a) {
            $aid = (int) $a['application_id'];
            $label = '#' . $aid . ' ' . (string) $a['program_code'] . ' (' . (string) $a['stage'] . ')';
            $appOptions .= '<option value="' . $aid . '"' . ($aid === $selectedId ? ' selected' : '') . '>' . LayoutView::e($label) . '</option>';
            if ($aid !== $selectedId && $a['lead_application_id'] === null) {
                $leadOptions .= '<option value="' . $aid . '">' . LayoutView::e($label) . '</option>';
            }
        }

        $rows = $this->engine->listInstrumentRows($selectedId);
        $blockers = $this->engine->listStatutoryBlockers($selectedId);
        $checks = $this->engine->listSupplementalChecks($selectedId);
        $readiness = $this->engine->evaluateReadiness($selectedId);

        $gateBadge = $readiness['gate4_eligible']
            ? '<span class="badge badge-ok">Gate 4 Instrument Eligible</span>'
            : '<span class="badge badge-err">Gate 4 Blocked (' . count($readiness['statutory_blockers']) . ' Statutory Blockers, ' . count($readiness['cmo_deficiencies']) . ' CMO Deficiencies)</span>';
        $advCount = count($readiness['qa_advisories']);
        $subTabs = '<div class="subtab-bar">'
            . '<a class="subtab-link active" href="/instrument?application_id=' . $selectedId . '">Parts I–VII Checklist</a>'
            . '<a class="subtab-link" href="/curriculum?application_id=' . $selectedId . '">Curriculum &amp; OBTLP/IPR</a>'
            . '<a class="subtab-link" href="/calculators?application_id=' . $selectedId . '">PSG Quantitative Calculators</a>'
            . '<a class="subtab-link" href="/instrument/transmittal">CHED-NCR Transmittal Manifest</a>'
            . '</div>';
        $bannerHtml .= $subTabs;

        $opt = static function (string $val, string $label, string $current): string {
            $sel = $val === $current ? ' selected' : '';
            return '<option value="' . LayoutView::e($val) . '"' . $sel . '>' . $label . '</option>';
        };

        $blockerHtml = '';
        foreach ($blockers as $b) {
            $eff = (string) $b['effective_status'];
            $bCode = (string) $b['blocker_code'];
            $cls = $eff === 'CLEARED' ? 'badge-ok' : 'badge-err';
            $blockerHtml .= '<tr><td class="cell-nowrap"><code>' . LayoutView::e($bCode) . '</code></td>'
                . '<td><strong>' . LayoutView::e((string) $b['blocker_name']) . '</strong><br><span class="muted">' . LayoutView::e((string) $b['rule_summary']) . '</span></td>'
                . '<td class="cell-nowrap"><span class="badge ' . $cls . '">' . LayoutView::e($eff) . '</span></td>'
                . '<td><form method="post" action="/instrument/blocker" class="inline-form">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="application_id" value="' . $selectedId . '">'
                . '<input type="hidden" name="blocker_code" value="' . LayoutView::e($bCode) . '">'
                . '<select name="status" aria-label="Status for ' . LayoutView::e($bCode) . '">'
                . $opt('UNVERIFIED', 'Not Checked Yet (UNVERIFIED)', $eff)
                . $opt('CLEARED', 'Verified &amp; Ready (CLEARED)', $eff)
                . $opt('BLOCKED', 'Blocked / Missing (BLOCKED)', $eff)
                . '</select>'
                . '<input type="url" name="evidence_ref" aria-label="Evidence URL for ' . LayoutView::e($bCode) . '" placeholder="https://drive.google.com/..." value="' . LayoutView::e((string) ($b['evidence_ref'] ?? '')) . '">'
                . '<button type="submit" class="btn btn-sm">Save</button></form></td></tr>';
        }

        $rowHtml = '';
        foreach ($rows as $r) {
            $effStatus = (string) $r['effective_status'];
            $sev = (string) ($r['severity'] ?? 'NONE');
            $secCode = (string) $r['section_code'];
            $badgeCls = $effStatus === 'COMPLIED' ? 'badge-ok' : ($effStatus === 'NOT_COMPLIED' ? 'badge-err' : 'badge-warn');
            $inheritTag = !empty($r['inheritance_note'])
                ? '<br><span class="badge badge-neutral">' . LayoutView::e((string) $r['inheritance_note']) . '</span>'
                : '';
            $rowTint = $effStatus === 'COMPLIED' ? 'row-complied' : ($effStatus === 'NOT_COMPLIED' ? 'row-not-complied' : '');
            $rowHtml .= '<tr class="' . $rowTint . '" data-part="' . LayoutView::e((string) $r['part_type']) . '" data-status="' . LayoutView::e($effStatus) . '">'
                . '<td class="cell-nowrap"><code>' . LayoutView::e((string) $r['part_type']) . '</code><br><code>' . LayoutView::e($secCode) . '</code></td>'
                . '<td><strong>' . LayoutView::e((string) $r['title']) . '</strong><br><span class="muted">' . LayoutView::e((string) $r['governing_basis']) . '</span>' . $inheritTag . '</td>'
                . '<td class="cell-nowrap"><code>' . LayoutView::e((string) ($r['pic_code'] ?? 'UNASSIGNED')) . '</code></td>'
                . '<td class="cell-nowrap"><span class="badge ' . $badgeCls . '">' . LayoutView::e($effStatus) . '</span></td>'
                . '<td><form method="post" action="/instrument/row" class="inline-form">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="application_id" value="' . $selectedId . '">'
                . '<input type="hidden" name="section_code" value="' . LayoutView::e($secCode) . '">'
                . '<select name="status" aria-label="Status for ' . LayoutView::e($secCode) . '">'
                . $opt('PENDING', 'Not Checked (PENDING)', $effStatus)
                . $opt('COMPLIED', 'Complied / Ready (COMPLIED)', $effStatus)
                . $opt('NOT_COMPLIED', 'Needs Fix (NOT_COMPLIED)', $effStatus)
                . '</select>'
                . '<select name="severity" aria-label="Severity for ' . LayoutView::e($secCode) . '">'
                . $opt('NONE', 'No Issue (NONE)', $sev)
                . $opt('CMO_DEFICIENCY', 'Required CHED Fix (CMO_DEFICIENCY)', $sev)
                . $opt('QA_ADVISORY', 'Optional QA Note (QA_ADVISORY)', $sev)
                . '</select>'
                . '<input type="url" name="drive_url" aria-label="Drive URL for ' . LayoutView::e($secCode) . '" placeholder="https://drive.google.com/..." value="' . LayoutView::e((string) ($r['drive_url'] ?? '')) . '">'
                . '<input type="text" name="evidence_notes" aria-label="Observations for ' . LayoutView::e($secCode) . '" placeholder="Notes" value="' . LayoutView::e((string) ($r['evidence_notes'] ?? '')) . '">'
                . '<button type="submit" class="btn btn-sm">Update</button></form></td></tr>';
        }

        $suppHtml = '';
        foreach ($checks as $chk) {
            $chkCode = (string) $chk['check_code'];
            $chkStatus = (string) $chk['status'];
            $suppHtml .= '<tr><td class="cell-nowrap"><code>' . LayoutView::e($chkCode) . '</code></td>'
                . '<td>' . LayoutView::e((string) $chk['label']) . '</td>'
                . '<td class="cell-nowrap"><code>' . LayoutView::e((string) $chk['required_stage']) . '</code></td>'
                . '<td class="cell-nowrap"><span class="badge badge-neutral">' . LayoutView::e($chkStatus) . '</span></td>'
                . '<td><form method="post" action="/instrument/supplemental" class="inline-form">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="application_id" value="' . $selectedId . '">'
                . '<input type="hidden" name="check_code" value="' . LayoutView::e($chkCode) . '">'
                . '<select name="status" aria-label="Status for ' . LayoutView::e($chkCode) . '">'
                . $opt('PENDING', 'Not Checked (PENDING)', $chkStatus)
                . $opt('COMPLIED', 'Complied / Ready (COMPLIED)', $chkStatus)
                . $opt('NOT_COMPLIED', 'Needs Fix (NOT_COMPLIED)', $chkStatus)
                . '</select>'
                . '<input type="url" name="evidence_ref" aria-label="Evidence URL for ' . LayoutView::e($chkCode) . '" placeholder="https://drive.google.com/..." value="' . LayoutView::e((string) ($chk['evidence_ref'] ?? '')) . '">'
                . '<button type="submit" class="btn btn-sm">Save</button></form></td></tr>';
        }

        $body = $bannerHtml
            . '<div class="card"><h1>CHED Evaluation Instrument (Part I &amp; Part II)</h1>'
            . '<p>' . $gateBadge . ' <span class="badge badge-neutral">' . $advCount . ' QA Advisories (Non-Blocking)</span></p>'
            . '<form method="get" action="/instrument" class="inline-form"><label for="application_id">Application:</label>'
            . '<select id="application_id" name="application_id">' . $appOptions . '</select>'
            . '<button type="submit" class="btn btn-secondary btn-sm">Load</button></form> '
            . '<form method="post" action="/instrument/lead" class="inline-form">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $selectedId . '">'
            . '<label for="lead_application_id">Part I Lead:</label><select id="lead_application_id" name="lead_application_id">' . $leadOptions . '</select>'
            . '<button type="submit" class="btn btn-sm">Set Part I Lead</button></form></div>'
            . '<div class="card"><h2>7 Non-Negotiable Statutory Blockers (SB-01..SB-07)</h2>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Code</th><th>Blocker</th><th>Effective Status</th><th>Update</th></tr></thead><tbody>' . $blockerHtml . '</tbody></table></div></div>'
            . '<div class="card"><h2>Part I (10 Sections) &amp; Part II (12 Sections) — Excel Evaluation Grid</h2>'
            . '<div id="instrument-filter-bar" class="excel-toolbar">'
            . '<select id="filter-part" aria-label="Filter Part"><option value="ALL">All Parts</option><option value="PART_I">Part I General</option><option value="PART_II">Part II Program</option></select>'
            . '<select id="filter-status" aria-label="Filter Status"><option value="ALL">All Statuses</option><option value="PENDING">Not Checked</option><option value="COMPLIED">Complied</option><option value="NOT_COMPLIED">Needs Fix</option></select>'
            . '<input id="filter-search" type="text" placeholder="Search area, PIC, or Drive link...">'
            . '</div>'
            . '<div class="excel-wrap"><table id="instrument-excel-grid" class="excel-grid"><thead><tr><th>Part &amp; Area</th><th>Minimum Requirements &amp; Basis</th><th>PIC</th><th>Status</th><th>Documents Required, Observations &amp; Save</th></tr></thead><tbody>' . $rowHtml . '</tbody></table></div></div>'
            . '<div class="card"><h2>Supplemental SAS (RA 10173 / 11313 / 11036) &amp; Practicum Overlays</h2>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Code</th><th>Requirement</th><th>Stage</th><th>Status</th><th>Update</th></tr></thead><tbody>' . $suppHtml . '</tbody></table></div></div>';

        return LayoutView::render('CHED Instrument', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleRowPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $actorId = HttpGuard::authenticatedOfficerId($session);
        $appId = (int) ($post['application_id'] ?? 0);

        $this->engine->updateInstrumentRow(
            $appId,
            (string) ($post['section_code'] ?? ''),
            (string) ($post['status'] ?? 'PENDING'),
            isset($post['drive_url']) ? (string) $post['drive_url'] : null,
            (string) ($post['evidence_notes'] ?? ''),
            $actorId,
            isset($post['inherit_override']),
            (string) ($post['severity'] ?? 'NONE')
        );
        return ['status' => 200, 'html' => $this->showInstrument($session, $appId, '<div class="alert alert-ok">Instrument row updated.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $post
     * @return array{status: int, html: string}
     */
    public function handleBatchRowsPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $actorId = HttpGuard::authenticatedOfficerId($session);
        $appId = (int) ($post['application_id'] ?? 0);
        $rows = is_array($post['rows'] ?? null) ? $post['rows'] : [];
        $saved = 0;

        foreach ($rows as $secCode => $item) {
            if (!is_array($item)) {
                continue;
            }
            $this->engine->updateInstrumentRow(
                $appId,
                (string) $secCode,
                (string) ($item['status'] ?? 'PENDING'),
                isset($item['drive_url']) ? (string) $item['drive_url'] : null,
                (string) ($item['evidence_notes'] ?? ''),
                $actorId,
                !empty($item['inherit_override']),
                (string) ($item['severity'] ?? 'NONE')
            );
            $saved++;
        }

        return ['status' => 200, 'html' => $this->showInstrument($session, $appId, '<div class="alert alert-ok">Saved ' . $saved . ' evaluation row(s).</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, content_type: string, filename: string, body: string}
     */
    public function exportXlsxDownload(array $session, int $applicationId): array
    {
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN', 'BOT_MEMBER', 'QA_AUDITOR');
        $rollup = $this->rollup !== null ? $this->rollup->calculateApplicationRollup($applicationId) : ['program_code' => 'APP-' . $applicationId];
        $rows = $this->engine->listInstrumentRows($applicationId);
        $ctx = !empty($rollup['program_code']) ? $this->engine->listStreamlinedExportContext((string) $rollup['program_code']) : ['deliverables' => [], 'by_section' => [], 'findings_by_section' => []];
        $exporter = $this->exporter ?? new InstrumentXlsxExporter();
        $tmp = tempnam(sys_get_temp_dir(), 'rqat_xlsx_') . '.xlsx';
        $exporter->exportXlsx($rollup, $rows, $tmp, $ctx['deliverables'], $ctx['by_section'], $ctx['findings_by_section']);
        $bytes = (string) file_get_contents($tmp);
        if (is_file($tmp)) {
            unlink($tmp);
        }
        $code = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($rollup['program_code'] ?? 'EVAL')) ?: 'EVAL';
        return [
            'status' => 200,
            'content_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'filename' => "CHED_Evaluation_Tool_{$code}.xlsx",
            'body' => $bytes,
        ];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, content_type: string, filename: string, body: string}
     */
    public function exportPdfDownload(array $session, int $applicationId): array
    {
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN', 'BOT_MEMBER', 'QA_AUDITOR');
        $rollup = $this->rollup !== null ? $this->rollup->calculateApplicationRollup($applicationId) : ['program_code' => 'APP-' . $applicationId];
        $rows = $this->engine->listInstrumentRows($applicationId);
        $ctx = !empty($rollup['program_code']) ? $this->engine->listStreamlinedExportContext((string) $rollup['program_code']) : ['deliverables' => [], 'by_section' => [], 'findings_by_section' => []];
        $exporter = $this->exporter ?? new InstrumentXlsxExporter();
        $tmp = tempnam(sys_get_temp_dir(), 'rqat_pdf_') . '.pdf';
        $exporter->exportPdf($rollup, $rows, $tmp, $ctx['deliverables'], $ctx['by_section'], $ctx['findings_by_section']);
        $bytes = (string) file_get_contents($tmp);
        if (is_file($tmp)) {
            unlink($tmp);
        }
        $code = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($rollup['program_code'] ?? 'EVAL')) ?: 'EVAL';
        return [
            'status' => 200,
            'content_type' => 'application/pdf',
            'filename' => "CHED_Evaluation_Tool_{$code}.pdf",
            'body' => $bytes,
        ];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleBlockerPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $actorId = HttpGuard::authenticatedOfficerId($session);
        $appId = (int) ($post['application_id'] ?? 0);

        $this->engine->updateStatutoryBlocker(
            $appId,
            (string) ($post['blocker_code'] ?? ''),
            (string) ($post['status'] ?? 'UNVERIFIED'),
            isset($post['evidence_ref']) ? (string) $post['evidence_ref'] : null,
            $actorId
        );
        return ['status' => 200, 'html' => $this->showInstrument($session, $appId, '<div class="alert alert-ok">Statutory blocker updated.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleSupplementalPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'LINE_VP', 'PIC', 'MIS_ADMIN');
        $actorId = HttpGuard::authenticatedOfficerId($session);
        $appId = (int) ($post['application_id'] ?? 0);

        $this->engine->updateSupplementalCheck(
            $appId,
            (string) ($post['check_code'] ?? ''),
            (string) ($post['status'] ?? 'PENDING'),
            isset($post['evidence_ref']) ? (string) $post['evidence_ref'] : null,
            $actorId
        );
        return ['status' => 200, 'html' => $this->showInstrument($session, $appId, '<div class="alert alert-ok">Supplemental statutory check updated.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleLeadPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);
        $leadRaw = trim((string) ($post['lead_application_id'] ?? ''));
        $leadId = $leadRaw !== '' ? (int) $leadRaw : null;

        $this->engine->assignLeadApplication($appId, $leadId);
        return ['status' => 200, 'html' => $this->showInstrument($session, $appId, '<div class="alert alert-ok">Part I Lead inheritance updated.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showPsgCatalog(array $session, string $bannerHtml = ''): string
    {
        $programs = $this->catalog->listAll();
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $rowsHtml = '';
        foreach ($programs as $p) {
            $typeBadge = (int) $p['is_custom'] === 1
                ? '<span class="badge badge-warn">Custom</span>'
                : '<span class="badge badge-ok">Baseline PSG</span>';
            $rowsHtml .= '<tr><td><code>' . LayoutView::e((string) $p['program_code']) . '</code></td>'
                . '<td>' . LayoutView::e((string) $p['title']) . '</td>'
                . '<td>' . LayoutView::e((string) $p['cmo_basis']) . '</td>'
                . '<td>' . LayoutView::e((string) $p['institute_code']) . '</td>'
                . '<td>' . (int) $p['total_units'] . '</td>'
                . '<td>' . $typeBadge . '</td></tr>';
        }

        $body = $bannerHtml
            . '<div class="card"><h1>Extensible Program PSG Catalog</h1>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Code</th><th>Program Title</th><th>Governing CMO</th><th>Institute</th><th>Units</th><th>Source</th></tr></thead>'
            . '<tbody>' . $rowsHtml . '</tbody></table></div></div>'
            . '<div class="card"><h2>Add or Update Custom PSG (Requires Step-Up)</h2>'
            . '<form method="post" action="/psg-catalog" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div><label for="program_code">Program Code</label><input id="program_code" name="program_code" type="text" required></div>'
            . '<div><label for="title">Program Title</label><input id="title" name="title" type="text" required></div>'
            . '<div><label for="cmo_basis">CMO Basis</label><input id="cmo_basis" name="cmo_basis" type="text" required></div>'
            . '<div><label for="institute_code">Institute</label><input id="institute_code" name="institute_code" type="text" value="IICT" required></div>'
            . '<div><label for="total_units">Total Units</label><input id="total_units" name="total_units" type="number" min="0" max="300" value="150"></div>'
            . '<div><button type="submit" class="btn">Save PSG</button></div>'
            . '</form></div>';

        return LayoutView::render('PSG Catalog', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handlePsgPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'MIS_ADMIN');
        HttpGuard::requireFreshStepUp($session, 300);

        $this->catalog->upsertCustom($post);
        return ['status' => 200, 'html' => $this->showPsgCatalog($session, '<div class="alert alert-ok">PSG catalog entry saved.</div>')];
    }

    /**
     * Print-ready CHED-NCR Submission Transmittal & Physical Binder Manifest (ACTS-QA-FM-002).
     *
     * @param array<string, mixed> $session
     */
    public function showTransmittalManifest(array $session, \PDO $pdo): string
    {
        $rows = [];
        if ($pdo->query("SHOW TABLES LIKE 'v3_deliverables'")->fetchColumn() !== false) {
            $rows = $pdo->query(
                'SELECT d.ltr_code, d.item_code, d.doc_code, d.program_scope, d.stage, d.finalized_url, d.wet_signed_physical, o.full_name AS lead_name
                 FROM v3_deliverables d
                 INNER JOIN officers o ON o.officer_id = d.lead_officer_id
                 ORDER BY d.ltr_code, d.deliverable_id'
            )->fetchAll();
        }
        $tr = '';
        foreach ($rows as $r) {
            $tr .= '<tr>'
                . '<td><code>' . LayoutView::e((string) $r['ltr_code'] . ' ' . $r['item_code']) . '</code></td>'
                . '<td><strong>' . LayoutView::e((string) $r['doc_code']) . '</strong></td>'
                . '<td>' . LayoutView::e((string) $r['program_scope']) . '</td>'
                . '<td>' . LayoutView::e((string) $r['lead_name']) . '</td>'
                . '<td>' . LayoutView::e((string) $r['stage']) . '</td>'
                . '<td>' . (!empty($r['finalized_url']) ? '<a href="' . LayoutView::e((string) $r['finalized_url']) . '" target="_blank" rel="noopener">Finalized PDF</a>' : '<span class="muted">Pending</span>') . '</td>'
                . '<td>' . ((int) $r['wet_signed_physical'] === 1 ? 'Yes' : 'No') . '</td>'
                . '</tr>';
        }
        $body = LayoutView::screenGuide(
            'CHED-NCR Submission Transmittal & Physical Binder Manifest (Ref. 2026-11-16684)',
            'Print-ready transmittal manifest of all 140 deliverables, Finalized/ PDF Google Drive Viewer links, and Wet-Signed physical binder readiness for the January 27, 2027 submission.',
            'Back to 140-Deliverable Workbench',
            '/workbench'
        )
        . '<div class="card"><h1>CHED-NCR Transmittal &amp; Binder Manifest (' . count($rows) . ' Deliverables)</h1>'
        . '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th scope="col">Directive</th><th scope="col">Doc Code</th><th scope="col">Programs</th><th scope="col">Lead PIC</th><th scope="col">Stage</th><th scope="col">Finalized PDF Link</th><th scope="col">Wet-Signed</th></tr></thead><tbody>'
        . ($tr !== '' ? $tr : '<tr><td colspan="7" class="muted">No deliverables seeded yet.</td></tr>')
        . '</tbody></table></div></div>';
        return LayoutView::render('CHED-NCR Transmittal Manifest', $body, $session);
    }
}
