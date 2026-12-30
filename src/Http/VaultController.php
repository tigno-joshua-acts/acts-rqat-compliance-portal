<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\ApplicationIntakeService;
use App\Domain\ArtifactVaultService;
use App\Security\HttpGuard;
use RuntimeException;

final class VaultController
{
    public function __construct(
        private readonly ArtifactVaultService $vault,
        private readonly ApplicationIntakeService $intake
    ) {
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showVault(array $session, string $bannerHtml = ''): string
    {
        $artifacts = $this->vault->listArtifacts();
        $activeIndex = $this->vault->listActiveSubmissionArtifacts();
        $apps = $this->intake->listApplicationsWithPayments();
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $appOptions = '<option value="">Institutional / All</option>';
        foreach ($apps as $a) {
            $appOptions .= '<option value="' . (int) $a['application_id'] . '">'
                . LayoutView::e('#' . $a['application_id'] . ' ' . $a['program_code'] . ' (' . $a['stage'] . ')')
                . '</option>';
        }

        $artRows = '';
        $artOptions = '';
        $revOptions = '';
        foreach ($artifacts as $art) {
            $aid = (int) $art['artifact_id'];
            $artOptions .= '<option value="' . $aid . '">' . LayoutView::e((string) $art['doc_code'] . ' — ' . (string) $art['title']) . '</option>';
            $revs = $this->vault->listRevisions($aid);
            $revTags = '';
            foreach ($revs as $r) {
                $rid = (int) $r['revision_id'];
                $cls = match ((string) $r['status']) {
                    'RELEASED_PDF' => 'badge-ok',
                    'HYGIENE_PASSED' => 'badge-neutral',
                    'HYGIENE_BLOCKED' => 'badge-err',
                    default => 'badge-warn',
                };
                $revTags .= '<span class="badge ' . $cls . '">Rev ' . LayoutView::e((string) $r['revision_no']) . ': ' . LayoutView::e((string) $r['status']) . '</span> ';
                if ($r['status'] === 'HYGIENE_PASSED') {
                    $revOptions .= '<option value="' . $rid . '">' . LayoutView::e((string) $art['doc_code'] . ' Rev ' . (string) $r['revision_no']) . '</option>';
                }
            }
            $artRows .= '<tr><td><code>' . LayoutView::e((string) $art['master_list_code']) . '</code></td>'
                . '<td><code>' . LayoutView::e((string) $art['doc_code']) . '</code><br><span class="muted">' . LayoutView::e((string) $art['artifact_class']) . '</span></td>'
                . '<td>' . LayoutView::e((string) $art['title']) . '<br><span class="muted">' . LayoutView::e((string) $art['retention_rule']) . '</span></td>'
                . '<td>' . ($revTags !== '' ? $revTags : '<span class="muted">No revisions</span>') . '</td></tr>';
        }

        $activeRows = '';
        foreach ($activeIndex as $act) {
            $activeRows .= '<tr><td><code>' . LayoutView::e((string) $act['master_list_code']) . '</code></td>'
                . '<td><code>' . LayoutView::e((string) $act['doc_code']) . '</code></td>'
                . '<td>' . LayoutView::e((string) $act['title']) . '</td>'
                . '<td><code>' . LayoutView::e((string) $act['revision_no']) . '</code></td>'
                . '<td><code>' . LayoutView::e(substr((string) $act['pdf_sha256'], 0, 16)) . '...</code></td></tr>';
        }

        $body = $bannerHtml
            . LayoutView::screenGuide(
                'Step 5 — Controlled Files &amp; Hygiene Check',
                'Register official documents, generate clean ACTS .docx templates, run zero-leak hygiene scans, and lock final read-only PDFs.',
                'Next Step: Committee Approvals',
                '/workflow'
            )
            . LayoutView::caseStepBar(0, 5)
            . '<div class="card"><h1>3-Class Artifact Vault &amp; Hygiene Gate (LST-001..LST-003)</h1>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>List</th><th>Document Code &amp; Class</th><th>Title &amp; Retention</th><th>Revisions</th></tr></thead>'
            . '<tbody>' . $artRows . '</tbody></table></div></div>'
            . '<div class="card"><h2>Register Controlled Artifact</h2>'
            . '<form method="post" action="/vault/register" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div><label for="artifact_class">Class</label><select id="artifact_class" name="artifact_class">'
            . '<option value="maintained_doc">maintained_doc (LST-001)</option>'
            . '<option value="executed_legal_instrument">executed_legal_instrument (LST-002)</option>'
            . '<option value="immutable_primary_record">immutable_primary_record (LST-003)</option></select></div>'
            . '<div><label for="doc_code">Document Code</label><input id="doc_code" name="doc_code" type="text" placeholder="ACTS-IICT-MAN-001" required></div>'
            . '<div><label for="title">Title</label><input id="title" name="title" type="text" required></div>'
            . '<div><label for="unit_code">Unit</label><input id="unit_code" name="unit_code" type="text" value="QA"></div>'
            . '<div><label for="doc_type">Doc Type</label><input id="doc_type" name="doc_type" type="text" value="MAN"></div>'
            . '<div><label for="application_id">Application</label><select id="application_id" name="application_id">' . $appOptions . '</select></div>'
            . '<div><label for="effective_date">Effective Date</label><input id="effective_date" name="effective_date" type="date"></div>'
            . '<div><button type="submit" class="btn">Register Artifact</button></div>'
            . '</form></div>'
            . '<div class="card"><h2>Generate Controlled .docx (FM-001 / FM-002)</h2>'
            . '<form method="post" action="/vault/generate" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div><label for="gen_artifact_id">Artifact</label><select id="gen_artifact_id" name="artifact_id">' . $artOptions . '</select></div>'
            . '<div><label for="template_key">Template</label><select id="template_key" name="template_key">'
            . '<option value="FM001_LETTER_PORTRAIT">FM-001 Letter Portrait</option>'
            . '<option value="FM001_LETTER_LANDSCAPE">FM-001 Letter Landscape</option>'
            . '<option value="FM001_FOLIO_PORTRAIT">FM-001 Folio Portrait</option>'
            . '<option value="FM001_FOLIO_LANDSCAPE">FM-001 Folio Landscape</option>'
            . '<option value="FM002_LETTER">FM-002 Letterhead (Letter)</option>'
            . '<option value="FM002_FOLIO">FM-002 Letterhead (Folio)</option></select></div>'
            . '<div><label for="revision_no">Rev. No.</label><input id="revision_no" name="revision_no" type="text" value="00" required></div>'
            . '<div><label for="gen_eff">Effective Date</label><input id="gen_eff" name="effective_date" type="date" required></div>'
            . '<div><label for="sign_off_date">Sign-Off Date</label><input id="sign_off_date" name="sign_off_date" type="date" required></div>'
            . '<div><button type="submit" class="btn">Generate &amp; Scan .docx</button></div>'
            . '</form></div>'
            . '<div class="card"><h2>Upload Artifact &amp; Hygiene Scan</h2>'
            . '<form method="post" action="/vault/upload" enctype="multipart/form-data" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div><label for="up_artifact_id">Artifact</label><select id="up_artifact_id" name="artifact_id">' . $artOptions . '</select></div>'
            . '<div><label for="up_rev">Rev. No.</label><input id="up_rev" name="revision_no" type="text" value="00" required></div>'
            . '<div><label for="artifact_file">File (.docx/.xlsx/.pdf)</label><input id="artifact_file" name="artifact_file" type="file" required></div>'
            . '<div><button type="submit" class="btn">Upload &amp; Scan</button></div>'
            . '</form></div>'
            . '<div class="card"><h2>Release Read-Only PDF &amp; Archive Prior Revisions (Step-Up Required)</h2>'
            . '<form method="post" action="/vault/release" enctype="multipart/form-data" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div><label for="revision_id">HYGIENE_PASSED Revision</label><select id="revision_id" name="revision_id">' . $revOptions . '</select></div>'
            . '<div><label for="pdf_file">Read-Only PDF</label><input id="pdf_file" name="pdf_file" type="file" accept=".pdf" required></div>'
            . '<div><button type="submit" class="btn">Lock PDF &amp; Mark Prior OBSOLETE</button></div>'
            . '</form></div>'
            . '<div class="card"><h2>Active CHED Submission Index (RELEASED_PDF Only)</h2>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>List</th><th>Doc Code</th><th>Title</th><th>Rev</th><th>PDF SHA-256</th></tr></thead>'
            . '<tbody>' . $activeRows . '</tbody></table></div></div>';

        return LayoutView::render('Artifact Vault', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleRegister(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $actorId = HttpGuard::authenticatedOfficerId($session);

        $id = $this->vault->registerArtifact($post, $actorId);
        return ['status' => 200, 'html' => $this->showVault($session, '<div class="alert alert-ok">Artifact #' . $id . ' registered.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleGenerate(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $actorId = HttpGuard::authenticatedOfficerId($session);

        $res = $this->vault->generateControlledDocx(
            (int) ($post['artifact_id'] ?? 0),
            (string) ($post['template_key'] ?? ''),
            (string) ($post['revision_no'] ?? '00'),
            (string) ($post['effective_date'] ?? ''),
            (string) ($post['sign_off_date'] ?? ''),
            [],
            $actorId
        );
        return ['status' => 200, 'html' => $this->showVault($session, '<div class="alert alert-ok">Generated revision #' . $res['revision_id'] . ' (' . LayoutView::e((string) $res['status']) . ').</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $files
     * @return array{status: int, html: string}
     */
    public function handleUpload(array $session, array $post, array $files): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $actorId = HttpGuard::authenticatedOfficerId($session);

        $file = $files['artifact_file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Valid artifact file upload is required.', 422);
        }
        $ext = pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION);
        $res = $this->vault->ingestUploadedFile(
            (int) ($post['artifact_id'] ?? 0),
            (string) ($post['revision_no'] ?? '00'),
            (string) $file['tmp_name'],
            $ext,
            $actorId
        );
        $cls = $res['status'] === 'HYGIENE_PASSED' ? 'alert-ok' : 'alert-err';
        return ['status' => 200, 'html' => $this->showVault($session, '<div class="alert ' . $cls . '">Uploaded revision #' . $res['revision_id'] . ': ' . LayoutView::e((string) $res['status']) . '</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $files
     * @return array{status: int, html: string}
     */
    public function handleRelease(array $session, array $post, array $files): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'SECRETARIAT', 'MIS_ADMIN', 'PRESIDENT_BOT');
        HttpGuard::requireFreshStepUp($session, 300);

        $file = $files['pdf_file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Valid Read-Only PDF upload is required.', 422);
        }
        $res = $this->vault->releasePdf((int) ($post['revision_id'] ?? 0), (string) $file['tmp_name']);
        return ['status' => 200, 'html' => $this->showVault($session, '<div class="alert alert-ok">Revision #' . $res['revision_id'] . ' locked as ' . LayoutView::e((string) $res['status']) . '.</div>')];
    }
}
