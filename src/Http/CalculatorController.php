<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\ApplicationIntakeService;
use App\Domain\LeadershipFacultyService;
use App\Domain\LibraryLabCalculatorService;
use App\Domain\LoadInventoryService;
use App\Security\HttpGuard;

final class CalculatorController
{
    public function __construct(
        private readonly LeadershipFacultyService $leadershipFaculty,
        private readonly LoadInventoryService $loadInventory,
        private readonly LibraryLabCalculatorService $libraryLab,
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

        $summaryHtml = '';
        if ($applicationId > 0) {
            $lead = $this->leadershipFaculty->evaluateLeadership($applicationId);
            $fac = $this->leadershipFaculty->evaluateFacultyQuorumAndShares($applicationId);
            $load = $this->loadInventory->evaluateLoadsAndInventory($applicationId);
            $lib = $this->libraryLab->evaluateLibrary($applicationId);
            $lab = $this->libraryLab->evaluateLab($applicationId);

            $summaryHtml = '<ul>'
                . '<li>Leadership &amp; Recency: ' . ($lead['passed'] ? 'PASS' : 'DEFICIENT (' . count($lead['deficiencies']) . ')') . '</li>'
                . '<li>Faculty Quorum &amp; Shares: ' . ($fac['passed'] ? 'PASS' : 'DEFICIENT (' . count($fac['deficiencies']) . ')')
                . ' — FT Quorum: ' . $fac['metrics']['dedicated_ft_count']
                . ', FT Share: ' . $fac['metrics']['ft_core_share_pct'] . '%</li>'
                . '<li>Load &amp; PC Inventory: ' . ($load['passed'] ? 'PASS' : 'DEFICIENT (' . count($load['deficiencies']) . ')') . '</li>'
                . '<li>Library (CMO 22 s. 2021): ' . ($lib['passed'] ? 'PASS' : 'DEFICIENT (' . count($lib['deficiencies']) . ')') . ' (Advisories: ' . count($lib['advisories']) . ')</li>'
                . '<li>Laboratory &amp; GPU: ' . ($lab['passed'] ? 'PASS' : 'DEFICIENT (' . count($lab['deficiencies']) . ')') . ' (Advisories: ' . count($lab['advisories']) . ')</li>'
                . '</ul>';
        }

        $emptyHint = $applicationId <= 0
            ? '<div class="alert alert-warn">No program case found yet. <a href="/applications">Create a Program Application first</a>.</div>'
            : '';
        $body = $bannerHtml
            . LayoutView::screenGuide(
                'Step 4 — Faculty, Load &amp; Library Numbers',
                'Enter Dean/Chair experience, faculty loads (max 24u/30h), workstation counts, and CMO 22 library titles to check CHED thresholds.',
                'Next Step: Upload &amp; Audit Files',
                '/vault'
            )
            . LayoutView::caseStepBar($applicationId, 4)
            . $emptyHint
            . '<div class="card"><h1>Quantitative Calculators</h1>'
            . '<form method="get" action="/calculators" class="inline-form">'
            . '<label for="calc_app_id">Application</label>'
            . '<select id="calc_app_id" name="application_id">' . $appOptions . '</select>'
            . '<button type="submit" class="btn btn-secondary btn-sm">Switch</button>'
            . '</form>'
            . $summaryHtml . '</div>'
            . '<div class="card"><h2>Leadership Qualification</h2>'
            . '<form method="post" action="/calculators/leadership" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<div><label for="role">Role</label><select id="role" name="role"><option value="DEAN">DEAN</option><option value="PROGRAM_CHAIR">PROGRAM_CHAIR</option></select></div>'
            . '<div><label for="full_name">Full Name</label><input id="full_name" name="full_name" type="text" required></div>'
            . '<div><label for="highest_degree">Degree</label><input id="highest_degree" name="highest_degree" type="text" value="MSCS"></div>'
            . '<div><label for="recency_route">Recency Route</label><select id="recency_route" name="recency_route"><option value="MASTERS_3_IN_5">MASTERS_3_IN_5</option><option value="ALLIED_DOCTORATE_10_IN_12">ALLIED_DOCTORATE_10_IN_12</option></select></div>'
            . '<div><label for="relevant_years_in_window">Years</label><input id="relevant_years_in_window" name="relevant_years_in_window" type="number" value="3"></div>'
            . '<div><button type="submit" class="btn">Save Leadership</button></div>'
            . '</form></div>'
            . '<div class="card"><h2>Faculty &amp; PC Inventory</h2>'
            . '<form method="post" action="/calculators/faculty" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<div><label for="faculty_code">Faculty Code</label><input id="faculty_code" name="faculty_code" type="text" required></div>'
            . '<div><label for="fac_name">Full Name</label><input id="fac_name" name="full_name" type="text" required></div>'
            . '<div><label for="employment_type">Type</label><select id="employment_type" name="employment_type"><option value="FT">FT</option><option value="PT">PT</option></select></div>'
            . '<div><label for="degree_tier">Tier</label><select id="degree_tier" name="degree_tier"><option value="MSCS">MSCS</option><option value="MASTERS">MASTERS</option><option value="DOCTORATE">DOCTORATE</option><option value="BS">BS</option></select></div>'
            . '<div><button type="submit" class="btn">Save Faculty</button></div>'
            . '</form></div>'
            . '<div class="card"><h2>Library &amp; Lab Assessment</h2>'
            . '<form method="post" action="/calculators/library-lab" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<div><label for="student_population">Population</label><input id="student_population" name="student_population" type="number" value="500"></div>'
            . '<div><label for="titles_count">Library Titles</label><input id="titles_count" name="titles_count" type="number" value="3000"></div>'
            . '<div><label for="total_workstations">Lab Workstations</label><input id="total_workstations" name="total_workstations" type="number" value="100"></div>'
            . '<div><label for="bandwidth_mbps">Bandwidth (Mbps)</label><input id="bandwidth_mbps" name="bandwidth_mbps" type="number" step="0.5" value="50"></div>'
            . '<div><button type="submit" class="btn">Save Library &amp; Lab</button></div>'
            . '</form></div>';

        return LayoutView::render('Quantitative Calculators', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleLeadershipPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);

        $this->leadershipFaculty->upsertLeadership($appId, $post);
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">Leadership record saved.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleFacultyPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);

        if (!empty($post['faculty_code'])) {
            $fid = $this->leadershipFaculty->upsertFaculty($post);
            if (!empty($post['course_code'])) {
                $this->leadershipFaculty->addAssignment(
                    $appId,
                    $fid,
                    (string) $post['course_code'],
                    (string) ($post['term_label'] ?? 'Y1S1'),
                    (float) ($post['units'] ?? 3.0),
                    (float) ($post['contact_hrs_wk'] ?? 3.0),
                    (string) ($post['prep_code'] ?? $post['course_code']),
                    (string) ($post['course_category'] ?? 'CORE_PROF')
                );
            }
        }
        if (isset($post['faculty_room_pcs'])) {
            $this->loadInventory->upsertPcInventory(
                $appId,
                (int) $post['faculty_room_pcs'],
                (int) ($post['fte_faculty_count'] ?? 0),
                (int) ($post['admin_headcount'] ?? 0)
            );
        }
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">Faculty &amp; inventory updated.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleLibraryLabPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);

        $this->libraryLab->upsertLibrary($appId, $post);
        $this->libraryLab->upsertLab($appId, $post);
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">Library &amp; Lab calculators updated.</div>')];
    }
}
