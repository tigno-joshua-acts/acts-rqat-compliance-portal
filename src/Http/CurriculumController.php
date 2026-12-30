<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\ApplicationIntakeService;
use App\Domain\CurriculumService;
use App\Domain\ObeIprService;
use App\Domain\UtilizationService;
use App\Security\HttpGuard;

final class CurriculumController
{
    public function __construct(
        private readonly CurriculumService $curriculum,
        private readonly UtilizationService $utilization,
        private readonly ObeIprService $obeIpr,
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

        $courseRows = '';
        $courseOptions = '';
        $evalHtml = '';
        $utilHtml = '';
        $obtlHtml = '';
        $obeHtml = '';

        if ($applicationId > 0) {
            $courses = $this->curriculum->listCourses($applicationId);
            foreach ($courses as $c) {
                $cid = (int) $c['course_id'];
                $courseOptions .= '<option value="' . $cid . '">' . LayoutView::e((string) $c['course_code'] . ' — ' . (string) $c['course_title']) . '</option>';
                $courseRows .= '<tr>'
                    . '<td>Y' . (int) $c['year_level'] . ' S' . LayoutView::e((string) $c['semester']) . '</td>'
                    . '<td>' . LayoutView::e((string) $c['course_code']) . '</td>'
                    . '<td>' . LayoutView::e((string) $c['course_title']) . '</td>'
                    . '<td>' . LayoutView::e((string) $c['course_cluster']) . '</td>'
                    . '<td>' . LayoutView::e((string) $c['lec_units'] . ' / ' . (string) $c['lab_units']) . '</td>'
                    . '<td>' . LayoutView::e((string) $c['scheduled_contact_hours_wk']) . '</td>'
                    . '</tr>';
            }

            $eval = $this->curriculum->evaluateCurriculum($applicationId);
            $evalBadge = $eval['passed'] ? '<span class="badge badge-ok">CHED PSG PASS</span>' : '<span class="badge badge-err">DEFICIENCIES (' . count($eval['deficiencies']) . ')</span>';
            $defList = '';
            foreach ($eval['deficiencies'] as $d) {
                $defList .= '<li><strong>' . LayoutView::e($d['code']) . ':</strong> ' . LayoutView::e($d['message']) . '</li>';
            }
            $evalHtml = '<p>' . $evalBadge . ' GE: ' . $eval['totals']['ge_total'] . 'u | PATHFIT: ' . $eval['totals']['pe_total'] . 'u | NSTP: ' . $eval['totals']['nstp_total'] . 'u | Institutional: ' . $eval['totals']['institutional_total'] . 'u</p>'
                . ($defList !== '' ? '<ul>' . $defList . '</ul>' : '');

            $util = $this->utilization->evaluateUtilization($applicationId);
            $utilHtml = '<p>Room Conflicts: ' . count($util['conflicts']) . ' | Capacity Overruns: ' . count($util['capacity_overruns'])
                . ' | <a href="/curriculum/utilization/export?application_id=' . $applicationId . '">Export Utilization CSV</a></p>';

            $obtl = $this->obeIpr->evaluateObtl($applicationId);
            $obtlHtml = '<p>4-Year OBTLP Status: ' . ($obtl['passed'] ? '<span class="badge badge-ok">COMPLETE</span>' : '<span class="badge badge-warn">INCOMPLETE (' . count($obtl['deficiencies']) . ')</span>') . '</p>';

            $obeIpr = $this->obeIpr->evaluateObeIpr($applicationId);
            $obeHtml = '<p>6-Deliverable OBE/ISA &amp; IPR Manual: ' . ($obeIpr['passed'] ? '<span class="badge badge-ok">READY</span>' : '<span class="badge badge-warn">PENDING (' . count($obeIpr['deficiencies']) . ')</span>') . '</p>';
        }

        $emptyHint = $applicationId <= 0
            ? '<div class="alert alert-warn">No program case found yet. <a href="/applications">Create a Program Application first</a>.</div>'
            : '';
        $body = $bannerHtml
            . LayoutView::screenGuide(
                'Curriculum, Schedules &amp; Syllabi',
                'Add prospectus courses, check room/section capacity conflicts, and verify 4-year OBTL syllabi and OBE/IPR deliverables.',
                'Next Step: Check Faculty &amp; Library Numbers',
                '/calculators' . ($applicationId > 0 ? '?application_id=' . $applicationId : '')
            )
            . LayoutView::caseStepBar($applicationId, 4)
            . $emptyHint
            . '<div class="card"><h1>Curriculum &amp; OBE Workspace</h1>'
            . '<form method="get" action="/curriculum" class="inline-form">'
            . '<label for="app_id">Application</label>'
            . '<select id="app_id" name="application_id">' . $appOptions . '</select>'
            . '<button type="submit" class="btn btn-secondary btn-sm">Switch</button>'
            . '</form>'
            . $evalHtml . $utilHtml . $obtlHtml . $obeHtml . '</div>'
            . '<div class="card"><h2>Add Prospectus Course</h2>'
            . '<form method="post" action="/curriculum/courses" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<div><label for="year_level">Year</label><input id="year_level" name="year_level" type="number" min="1" max="4" value="1" required></div>'
            . '<div><label for="semester">Semester</label><input id="semester" name="semester" type="text" value="1" required></div>'
            . '<div><label for="course_code">Code</label><input id="course_code" name="course_code" type="text" required></div>'
            . '<div><label for="course_title">Title</label><input id="course_title" name="course_title" type="text" required></div>'
            . '<div><label for="course_cluster">Cluster</label><input id="course_cluster" name="course_cluster" type="text" value="PSG_CORE" required></div>'
            . '<div><label for="lec_units">Lec / Lab</label><input id="lec_units" name="lec_units" type="number" step="0.5" value="2"><input name="lab_units" type="number" step="0.5" value="1"></div>'
            . '<div><label for="scheduled_contact_hours_wk">Contact Hrs/Wk</label><input id="scheduled_contact_hours_wk" name="scheduled_contact_hours_wk" type="number" step="0.5" value="5"></div>'
            . '<div><button type="submit" class="btn">Save Course</button></div>'
            . '</form>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Term</th><th>Code</th><th>Title</th><th>Cluster</th><th>Lec/Lab</th><th>Hrs/Wk</th></tr></thead>'
            . '<tbody>' . $courseRows . '</tbody></table></div></div>'
            . '<div class="card"><h2>Room &amp; Section Utilization</h2>'
            . '<form method="post" action="/curriculum/utilization" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<div><label for="room_code">Room</label><input id="room_code" name="room_code" type="text" required></div>'
            . '<div><label for="room_type">Type</label><select id="room_type" name="room_type"><option value="CLASSROOM">CLASSROOM</option><option value="LAB">LAB</option></select></div>'
            . '<div><label for="capacity">Capacity</label><input id="capacity" name="capacity" type="number" value="35" required></div>'
            . '<div><label for="sched_course_id">Course</label><select id="sched_course_id" name="course_id">' . $courseOptions . '</select></div>'
            . '<div><label for="section_code">Section</label><input id="section_code" name="section_code" type="text" required></div>'
            . '<div><label for="day_of_week">Day</label><input id="day_of_week" name="day_of_week" type="text" value="MON" required></div>'
            . '<div><label for="start_time">Start / End</label><input id="start_time" name="start_time" type="text" value="08:00:00"><input name="end_time" type="text" value="11:00:00"></div>'
            . '<div><label for="signed_by">Signed By</label><input id="signed_by" name="signed_by" type="text" required></div>'
            . '<div><button type="submit" class="btn">Add Schedule</button></div>'
            . '</form></div>';

        return LayoutView::render('Curriculum & OBE', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleCoursePost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $actorId = HttpGuard::authenticatedOfficerId($session);
        $appId = (int) ($post['application_id'] ?? 0);

        $this->curriculum->addCourse($appId, $post, $actorId);
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">Course saved.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleUtilizationPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);

        $roomId = $this->utilization->addRoom(
            (string) ($post['room_code'] ?? ''),
            (string) ($post['room_type'] ?? 'CLASSROOM'),
            (int) ($post['capacity'] ?? 35)
        );
        $this->utilization->addSchedule(
            $appId,
            (int) ($post['course_id'] ?? 0),
            $roomId,
            (string) ($post['section_code'] ?? ''),
            (string) ($post['cohort_type'] ?? 'INCOMING'),
            (int) ($post['section_size'] ?? 35),
            (string) ($post['day_of_week'] ?? 'MON'),
            (string) ($post['start_time'] ?? '08:00:00'),
            (string) ($post['end_time'] ?? '11:00:00'),
            (string) ($post['signed_by'] ?? '')
        );
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">Room schedule saved.</div>')];
    }

    public function exportUtilizationCsv(int $applicationId): string
    {
        return $this->utilization->exportCsv($applicationId);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleObtlPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);
        $courseId = (int) ($post['course_id'] ?? 0);

        if (!empty($post['po_code']) && !empty($post['po_level'])) {
            $this->obeIpr->upsertPoMap($appId, $courseId, (string) $post['po_code'], (string) $post['po_level']);
        }
        $this->obeIpr->upsertObtl($appId, $courseId, $post);
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">OBTLP saved.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleObeIprPost(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);

        if (!empty($post['deliverable_code'])) {
            $this->obeIpr->updateDeliverable($appId, (string) $post['deliverable_code'], $post);
        }
        if (isset($post['bot_resolution_no'])) {
            $this->obeIpr->upsertIprManual($appId, [
                'bot_resolution_no' => $post['bot_resolution_no'],
                'president_signed' => $post['president_signed'] ?? 0,
                'toc_clean' => $post['toc_clean'] ?? 0,
                'disclosure_forms_attached' => $post['disclosure_forms_attached'] ?? 0,
                'open_source_cc_rules_present' => $post['open_source_cc_rules_present'] ?? 0,
                'drive_url' => $post['ipr_drive_url'] ?? '',
            ]);
        }
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">OBE/ISA &amp; IPR updated.</div>')];
    }
}
