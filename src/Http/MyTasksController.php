<?php

declare(strict_types=1);

namespace App\Http;

use PDO;

final class MyTasksController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showMyTasks(array $session): string
    {
        $officerId = (int) ($session['officer_id'] ?? 0);

        $picStmt = $this->pdo->prepare('SELECT pic_code FROM pic_deliverable_mappings WHERE officer_id = :oid');
        $picStmt->execute([':oid' => $officerId]);
        $picCodes = $picStmt->fetchAll(PDO::FETCH_COLUMN);

        $instRowsHtml = '';
        if ($picCodes !== []) {
            $in = implode(',', array_fill(0, count($picCodes), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT a.application_id, a.program_code, s.part_type, s.section_code, s.title, s.pic_code,
                        COALESCE(r.status, 'PENDING') AS status
                 FROM instrument_sections s
                 CROSS JOIN applications a
                 LEFT JOIN application_instrument_rows r
                   ON r.application_id = a.application_id AND r.section_id = s.section_id
                 WHERE s.pic_code IN ({$in})
                   AND COALESCE(r.status, 'PENDING') <> 'COMPLIED'
                 ORDER BY a.application_id ASC, s.section_order ASC
                 LIMIT 50"
            );
            $stmt->execute(array_values($picCodes));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $instRowsHtml .= '<tr>'
                    . '<td>' . LayoutView::e((string) $r['program_code']) . '</td>'
                    . '<td><code>' . LayoutView::e((string) $r['pic_code']) . '</code></td>'
                    . '<td>' . LayoutView::e((string) $r['part_type'] . ' — ' . $r['title']) . '</td>'
                    . '<td><span class="badge badge-warn">' . LayoutView::e((string) $r['status']) . '</span></td>'
                    . '<td><a class="btn btn-sm" href="/instrument?application_id=' . (int) $r['application_id'] . '">Update in Grid</a></td>'
                    . '</tr>';
            }
        }

        $capaStmt = $this->pdo->prepare(
            "SELECT f.application_id, a.program_code, f.finding_code, f.atomic_deliverable,
                    f.draft_status, f.signed_status, f.gdrive_status, f.mock_status
             FROM capa_findings f
             INNER JOIN applications a ON a.application_id = f.application_id
             WHERE (f.lead_pic_officer_id = :oid_a OR f.joint_pic_officer_id = :oid_b)
               AND f.mock_status <> 'COMPLIED'
             ORDER BY f.target_date ASC"
        );
        $capaStmt->execute([':oid_a' => $officerId, ':oid_b' => $officerId]);
        $capaHtml = '';
        foreach ($capaStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $capaHtml .= '<tr>'
                . '<td>' . LayoutView::e((string) $c['program_code']) . '</td>'
                . '<td><strong>' . LayoutView::e((string) $c['finding_code']) . '</strong></td>'
                . '<td>' . LayoutView::e((string) $c['atomic_deliverable']) . '</td>'
                . '<td>' . LayoutView::e((string) $c['draft_status'] . ' -> ' . $c['signed_status'] . ' -> ' . $c['gdrive_status']) . '</td>'
                . '<td><a class="btn btn-sm" href="/capa?application_id=' . (int) $c['application_id'] . '">Open CAPA</a></td>'
                . '</tr>';
        }

        $revStmt = $this->pdo->query(
            "SELECT w.workflow_item_id, w.application_id, a.program_code, w.title, w.current_gate, w.gate_status
             FROM workflow_items w
             INNER JOIN applications a ON a.application_id = w.application_id
             WHERE w.gate_status IN ('IN_PROGRESS', 'CHANGES_REQUESTED', 'GATE_HOLD')
             ORDER BY w.workflow_item_id DESC LIMIT 30"
        );
        $revHtml = '';
        foreach ($revStmt->fetchAll(PDO::FETCH_ASSOC) as $rv) {
            $revHtml .= '<tr>'
                . '<td>' . LayoutView::e((string) $rv['program_code']) . '</td>'
                . '<td>' . LayoutView::e((string) $rv['title']) . '</td>'
                . '<td>Gate ' . (int) $rv['current_gate'] . '</td>'
                . '<td><span class="badge badge-neutral">' . LayoutView::e((string) $rv['gate_status']) . '</span></td>'
                . '<td><a class="btn btn-sm" href="/workflow?application_id=' . (int) $rv['application_id'] . '">Review</a></td>'
                . '</tr>';
        }

        $body = '<div class="card"><h1>My Assigned Deliverables &amp; Review Queue</h1>'
            . '<p class="muted">Track your CHED Evaluation Instrument items, CAPA deliverables, and documents awaiting committee review in one place.</p>'
            . '<h2>1. My CHED Instrument Items (' . ($picCodes !== [] ? LayoutView::e(implode(', ', $picCodes)) : 'No PIC Code Assigned') . ')</h2>'
            . ($instRowsHtml !== '' ? '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Program</th><th>PIC</th><th>Requirement</th><th>Status</th><th>Action</th></tr></thead><tbody>' . $instRowsHtml . '</tbody></table></div>' : '<p class="muted">No pending instrument items for your PIC assignment.</p>')
            . '<h2 class="mt-4">2. My CAPA Remediation Deliverables</h2>'
            . ($capaHtml !== '' ? '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Program</th><th>Code</th><th>Deliverable</th><th>Lifecycle</th><th>Action</th></tr></thead><tbody>' . $capaHtml . '</tbody></table></div>' : '<p class="muted">No pending CAPA findings assigned to you.</p>')
            . '<h2 class="mt-4">3. Documents Ready for Committee Review</h2>'
            . ($revHtml !== '' ? '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Program</th><th>Deliverable</th><th>Gate</th><th>Status</th><th>Action</th></tr></thead><tbody>' . $revHtml . '</tbody></table></div>' : '<p class="muted">No deliverables currently awaiting committee review.</p>')
            . '</div>';

        return LayoutView::render('My Tasks & Reviews', $body, $session);
    }
}
