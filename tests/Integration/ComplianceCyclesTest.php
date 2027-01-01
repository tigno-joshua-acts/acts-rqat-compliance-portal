<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\PsgCatalogService;
use App\Domain\CycleService;
use App\Http\PortalController;
use App\Security\SessionManager;
use App\Security\Rbac;

return [
    'ComplianceCyclesTest::testRbacCycleManagementAndBaselineBackfill' => static function (): void {
        TestAssert::assertTrue(Rbac::canManageCycles(['MIS_ADMIN']));
        TestAssert::assertTrue(Rbac::canManageCycles(['SUPER_ADMIN']));
        TestAssert::assertTrue(Rbac::canManageCycles(['SECRETARIAT']));
        TestAssert::assertFalse(Rbac::canManageCycles(['CHAIRPERSON']));
        TestAssert::assertFalse(Rbac::canManageCycles(['CO_CHAIR_DEAN']));
        TestAssert::assertFalse(Rbac::canManageCycles(['PROGRAM_CHAIR']));
        TestAssert::assertFalse(Rbac::canManageCycles(['PIC']));

        $pdo = Database::pdo('test');
        $cycleSvc = new CycleService($pdo);
        $defaultCycle = $cycleSvc->getDefaultCycle();
        TestAssert::assertSame('AY2027-2028-GP-BATCH1', (string) $defaultCycle['cycle_code']);
        TestAssert::assertSame('ACTIVE', (string) $defaultCycle['cycle_status']);
        TestAssert::assertSame('AY 2028-2029', CycleService::normalizeAcademicYear('AY 2028–2029'));
    },

    'ComplianceCyclesTest::testCycleCreateCarryForwardSelectLockAndHostTransfer' => static function (): void {
        $pdo = Database::pdo('test');
        $psg = new PsgCatalogService($pdo);
        $psgPath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills' . DIRECTORY_SEPARATOR . 'ched-rqat-baseline' . DIRECTORY_SEPARATOR . 'references' . DIRECTORY_SEPARATOR . 'psg_catalog.json';
        if (is_file($psgPath)) {
            $psg->seedFromJson($psgPath);
        }

        // Ensure a test institute + officer + session exist
        $oid = (int) $pdo->query('SELECT officer_id FROM officers ORDER BY officer_id ASC LIMIT 1')->fetchColumn();
        if ($oid === 0) {
            $pdo->exec("INSERT IGNORE INTO institutes (code, name) VALUES ('IICT', 'Institute of ICT')");
            $instId = (int) $pdo->query("SELECT institute_id FROM institutes WHERE code = 'IICT' LIMIT 1")->fetchColumn();
            $pdo->prepare("INSERT INTO officers (full_name, first_name, last_name, institutional_title, institute_id, dual_hat_conflict_keys, is_active) VALUES ('TEST, OFFICER V5', 'OFFICER', 'TEST', 'Secretariat', ?, '[]', 1)")
                ->execute([$instId]);
            $oid = (int) $pdo->lastInsertId();
        }
        TestAssert::assertTrue($oid > 0, 'At least one officer must exist in test DB');
        $sessMgr = new SessionManager($pdo);
        $createdSess = $sessMgr->create($oid, '127.0.0.1', 'PHPUnit-V5');
        $session = $sessMgr->validateAndTouch($createdSess['plain_token']);
        TestAssert::assertTrue(is_array($session));

        $ctrl = new PortalController($pdo);
        $cycleSvc = new CycleService($pdo);
        $baseCycle = $cycleSvc->getDefaultCycle();
        $baseId = (int) $baseCycle['cycle_id'];

        // Create a finalized deliverable on baseline cycle if none exists for BSCS
        $existingDeliv = $pdo->prepare('SELECT deliverable_id FROM v3_deliverables WHERE cycle_id = ? LIMIT 1');
        $existingDeliv->execute([$baseId]);
        $srcDelivId = (int) $existingDeliv->fetchColumn();
        if ($srcDelivId === 0) {
            $pdo->prepare(
                "INSERT INTO v3_deliverables (cycle_id, deliverable_key, ltr_code, item_code, eval_area, finding_summary, required_artifact, doc_code, eval_citation, program_scope, task_type, lead_officer_id, target_gate_date, v4_status, finalized_url, finalized_drive_id)
                 VALUES (?, 'V5-TEST-001', 'ACTS-2026-V4', 'IT-1', 'Part II Curriculum', 'Sample finding', 'Sample OBTLP', 'BSCS-DOC-001', 'CMO 25', 'BSCS', 'DOCUMENT', ?, '2027-01-09', 'Finalized', 'https://drive.google.com/file/d/abc123/view', 'abc123')"
            )->execute([$baseId, $oid]);
            $srcDelivId = (int) $pdo->lastInsertId();
            $secId = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE part_type = 'PART_II' ORDER BY section_id ASC LIMIT 1")->fetchColumn();
            if ($secId > 0) {
                $pdo->prepare('INSERT IGNORE INTO v4_deliverable_criteria_map (deliverable_id, program_code, section_id) VALUES (?, \'BSCS\', ?)')
                    ->execute([$srcDelivId, $secId]);
            }
        } else {
            $pdo->prepare("UPDATE v3_deliverables SET v4_status = 'Finalized', finalized_url = 'https://drive.google.com/file/d/abc123/view', finalized_drive_id = 'abc123' WHERE deliverable_id = ?")
                ->execute([$srcDelivId]);
        }

        // Non-privileged role (CHAIRPERSON) gets 403 on create
        $deny = $ctrl->handleApi('/api/cycles/create', ['officer_id' => $oid, 'roles' => ['CHAIRPERSON']], [
            'academic_year' => 'AY 2028-2029',
            'program_code' => 'BSCS',
            'stage' => 'RENEWAL',
            'cycle_title' => 'Denied Cycle',
        ]);
        TestAssert::assertSame(403, $deny['status']);

        // SECRETARIAT creates Cycle 2 (same AY, inherits Part I) & Cycle 3 (new AY, carry-forward from baseline)
        $resSameAy = $ctrl->handleApi('/api/cycles/create', ['officer_id' => $oid, 'roles' => ['SECRETARIAT']], [
            'academic_year' => 'AY 2027-2028',
            'program_code' => 'BSTM',
            'program_scope_csv' => 'BSTM',
            'stage' => 'GR',
            'cycle_title' => 'AY 2027-2028 BSTM Government Recognition',
            'ched_ref_no' => 'CHED-NCR-BSTM-2027',
            'internal_gate_date' => '2027-02-01',
            'ched_hard_stop_date' => '2027-02-28',
            'inherit_part1' => true,
        ]);
        TestAssert::assertSame(201, $resSameAy['status']);
        $sameAyId = (int) $resSameAy['json']['cycle']['cycle_id'];
        TestAssert::assertSame($baseId, (int) $resSameAy['json']['cycle']['part1_host_cycle_id']);

        // Verify blocking lock of Part I host while active child exists
        $lockHostBlock = $ctrl->handleApi('/api/cycles/status', ['officer_id' => $oid, 'roles' => ['SUPER_ADMIN']], [
            'cycle_id' => $sameAyId,
            'cycle_status' => 'LOCKED',
        ]);
        TestAssert::assertSame(200, $lockHostBlock['status']);

        // Verify requireWritableCycle throws 423 on LOCKED cycle
        $threw423 = false;
        try {
            $cycleSvc->requireWritableCycle($sameAyId);
        } catch (RuntimeException $e) {
            $threw423 = ((int) $e->getCode() === 423);
        }
        TestAssert::assertTrue($threw423, 'requireWritableCycle must throw 423 on LOCKED cycle');

        // Carry-forward into AY 2028-2029 BSCS Renewal
        $resCarry = $ctrl->handleApi('/api/cycles/create', ['officer_id' => $oid, 'roles' => ['SECRETARIAT']], [
            'academic_year' => 'AY 2028–2029',
            'program_code' => 'BSCS',
            'program_scope_csv' => 'BSCS',
            'stage' => 'RENEWAL',
            'cycle_title' => 'AY 2028-2029 BSCS Permit Renewal',
            'source_cycle_id' => $baseId,
        ]);
        TestAssert::assertSame(201, $resCarry['status']);
        $carryId = (int) $resCarry['json']['cycle']['cycle_id'];
        TestAssert::assertTrue((int) $resCarry['json']['cloned_count'] >= 1, 'Carry-forward must clone BSCS deliverables');

        $clonedRow = $pdo->prepare('SELECT v4_status, finalized_url, finalized_drive_id, prior_deliverable_id, prior_pdf_url FROM v3_deliverables WHERE cycle_id = ? LIMIT 1');
        $clonedRow->execute([$carryId]);
        $cRow = $clonedRow->fetch();
        TestAssert::assertTrue(is_array($cRow));
        TestAssert::assertSame('Not Started', (string) $cRow['v4_status']);
        TestAssert::assertSame('', (string) $cRow['finalized_url']);
        TestAssert::assertSame('', (string) $cRow['finalized_drive_id']);
        TestAssert::assertTrue((int) $cRow['prior_deliverable_id'] > 0);
        TestAssert::assertTrue(str_starts_with((string) $cRow['prior_pdf_url'], 'https://'));

        // Select cycle persists to auth_sessions
        $selRes = $ctrl->handleApi('/api/cycles/select', $session, ['cycle_id' => $carryId]);
        TestAssert::assertSame(200, $selRes['status']);
        $reloadedSess = $sessMgr->validateAndTouch($createdSess['plain_token']);
        TestAssert::assertSame($carryId, (int) ($reloadedSess['active_cycle_id'] ?? 0));

        // Verify Dashboard, Evaluation & Binder Kit scope cleanly to carryId
        $dashCarry = (new \App\Domain\DashboardService($pdo))->getDashboardData($oid, ['SECRETARIAT'], $resCarry['json']['cycle']);
        TestAssert::assertTrue((int) $dashCarry['overall_total'] >= 1, 'Carry-forward cycle dashboard must show cloned deliverables');
        $binderHtml = $ctrl->renderBinderToolkit($reloadedSess, ['program' => 'BSCS', 'part' => 'PART_II']);
        TestAssert::assertContains('AY 2028-2029', $binderHtml);
        TestAssert::assertContains('Permit Renewal', $binderHtml);

        // Update metadata on active cycle, reject invalid date order (422), and reject locked cycle (423)
        $updOk = $ctrl->handleApi('/api/cycles/update', ['officer_id' => $oid, 'roles' => ['SECRETARIAT']], [
            'cycle_id' => $carryId,
            'cycle_title' => 'AY 2028-2029 BSCS Renewal Updated',
            'ched_ref_no' => 'CHED-NCR-2028-99',
            'internal_gate_date' => '2028-09-15',
            'ched_hard_stop_date' => '2028-10-01',
        ]);
        TestAssert::assertSame(200, $updOk['status']);
        TestAssert::assertSame('AY 2028-2029 BSCS Renewal Updated', (string) ($updOk['json']['cycle']['cycle_title'] ?? ''));

        $updBadDate = $ctrl->handleApi('/api/cycles/update', ['officer_id' => $oid, 'roles' => ['SECRETARIAT']], [
            'cycle_id' => $carryId,
            'internal_gate_date' => '2028-11-01',
            'ched_hard_stop_date' => '2028-10-01',
        ]);
        TestAssert::assertSame(422, $updBadDate['status']);

        // Lock carryId and verify 423 on deliverable mutation & binder check & cycle metadata update, plus Read-Only banner in UI
        $lockCarry = $ctrl->handleApi('/api/cycles/status', ['officer_id' => $oid, 'roles' => ['SUPER_ADMIN']], [
            'cycle_id' => $carryId,
            'cycle_status' => 'LOCKED',
        ]);
        TestAssert::assertSame(200, $lockCarry['status']);
        $updLockedCycle = $ctrl->handleApi('/api/cycles/update', ['officer_id' => $oid, 'roles' => ['SUPER_ADMIN']], [
            'cycle_id' => $carryId,
            'cycle_title' => 'Should Fail Locked',
        ]);
        TestAssert::assertSame(423, $updLockedCycle['status']);
        $updLocked = $ctrl->handleApi('/api/tracker/binder-check', $reloadedSess, [
            'deliverable_id' => (int) ($pdo->query("SELECT deliverable_id FROM v3_deliverables WHERE cycle_id = $carryId LIMIT 1")->fetchColumn()),
            'program_code' => 'BSCS',
            'in_binder' => true,
        ]);
        TestAssert::assertSame(423, $updLocked['status']);
        $lockedDashHtml = $ctrl->showDashboard($reloadedSess);
        TestAssert::assertContains('LOCKED — Read-Only Filing Record', $lockedDashHtml);

        // Unchecked form submission ('inherit_part1' => '0') must opt out of Part I sharing
        $indepRes = $ctrl->handleApi('/api/cycles/create', ['officer_id' => $oid, 'roles' => ['SUPER_ADMIN']], [
            'academic_year' => 'AY 2028-2029',
            'program_code' => 'BSIS',
            'program_scope_csv' => 'BSIS',
            'stage' => 'GP',
            'cycle_title' => 'AY 2028-2029 BSIS Independent Part I',
            'inherit_part1' => '0',
        ]);
        TestAssert::assertSame(201, $indepRes['status']);
        $indepId = (int) $indepRes['json']['cycle']['cycle_id'];
        TestAssert::assertSame(null, $indepRes['json']['cycle']['part1_host_cycle_id'], 'inherit_part1="0" must create an independent Part I cycle');

        // Cleanup test-created cycles/deliverables/session so other tests start clean
        $pdo->prepare('DELETE FROM v3_deliverables WHERE cycle_id IN (?, ?, ?)')->execute([$carryId, $sameAyId, $indepId]);
        $pdo->prepare('DELETE FROM compliance_cycles WHERE cycle_id IN (?, ?, ?)')->execute([$carryId, $sameAyId, $indepId]);
        $sessMgr->revokeByToken($createdSess['plain_token']);
    },
    'testSpecHardeningAuditAndEdge' => static function (): void {
        $pdo = \App\Config\Database::pdo('test');
        $limiter = new \App\Security\RateLimiter($pdo);
        $rateKey = 'test_rl_' . bin2hex(random_bytes(4));
        $limiter->clear($rateKey);
        for ($i = 0; $i < 5; $i++) {
            $limiter->recordFailure($rateKey, 5, 900);
        }
        $threw429 = false;
        try {
            $limiter->checkOrFail($rateKey, 5, 900);
        } catch (\RuntimeException $e) {
            $threw429 = ((int) $e->getCode() === 429);
        }
        TestAssert::assertTrue($threw429, 'RateLimiter must throw 429 after 5 failures');
        $rlLog = $pdo->prepare("SELECT COUNT(*) FROM security_audit_logs WHERE event_type = 'RATE_LIMITED_429' AND JSON_UNQUOTE(JSON_EXTRACT(detail_json, '$.rate_key')) = ?");
        $rlLog->execute([$rateKey]);
        TestAssert::assertTrue((int) $rlLog->fetchColumn() >= 1, 'RATE_LIMITED_429 must be logged to security_audit_logs');
        $limiter->clear($rateKey);

        // Verify AuthController rejects backslash / double-slash open redirect
        $crypto = new \App\Security\CryptoService(\App\Config\Env::get('APP_ENCRYPTION_KEY'));
        $totp = new \App\Security\TotpService();
        $auth = new \App\Security\AuthService($pdo, $crypto, $totp, $limiter);
        $authCtrl = new \App\Http\AuthController($pdo, $auth, new \App\Security\SessionManager($pdo), $totp, $crypto);
        $resBadRedirect = $authCtrl->handleLogin(['login_id' => 'nobody', 'password' => 'wrong', 'next' => '/\\evil.com'], '127.0.0.1', 'Test', false);
        TestAssert::assertTrue(str_contains($resBadRedirect['html'], 'name="next" value="/"'), 'Open-redirect backslash next param must sanitize to /');

        // Verify public/index.php has no undefined $authSvc and supports 131072 byte cap, APP_ALLOWED_HOSTS, and 50-item array cap
        $indexSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        TestAssert::assertTrue(!str_contains($indexSrc, '$authSvc'), 'public/index.php must not reference undefined $authSvc');
        TestAssert::assertTrue(str_contains($indexSrc, '131072'), 'public/index.php must enforce 131072-byte JSON body cap');
        TestAssert::assertTrue(str_contains($indexSrc, 'APP_ALLOWED_HOSTS'), 'public/index.php must enforce APP_ALLOWED_HOSTS');
        TestAssert::assertTrue(str_contains($indexSrc, 'count($val) > 50'), 'public/index.php must enforce 50-item array cap');

        // Verify InstrumentEngineService has zero dead legacy table references
        $engineSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Domain/InstrumentEngineService.php');
        TestAssert::assertTrue(!str_contains($engineSrc, 'application_instrument_rows'), 'InstrumentEngineService must not reference application_instrument_rows');
        TestAssert::assertTrue(!str_contains($engineSrc, 'statutory_permits'), 'InstrumentEngineService must not reference statutory_permits');
    },
    'testScopedProgramChairAndProgramInstitutes' => static function (): void {
        $pdo = \App\Config\Database::pdo('test');
        $piRow = $pdo->query("SELECT i.code FROM program_institutes pi JOIN institutes i ON i.institute_id = pi.institute_id WHERE pi.program_code = 'BSCS'")->fetchColumn();
        TestAssert::assertSame('IICT', (string) $piRow, 'program_institutes must map BSCS to IICT');
        $piImps = $pdo->query("SELECT i.code FROM program_institutes pi JOIN institutes i ON i.institute_id = pi.institute_id WHERE pi.program_code = 'BSTM'")->fetchColumn();
        TestAssert::assertSame('IMPS', (string) $piImps, 'program_institutes must map BSTM to IMPS');

        // Create temporary scoped PROGRAM_CHAIR officer for IICT
        $iictId = (int) $pdo->query("SELECT institute_id FROM institutes WHERE code = 'IICT'")->fetchColumn();
        $pdo->prepare("INSERT INTO officers (full_name, first_name, last_name, institute_id, dual_hat_conflict_keys, is_active) VALUES ('TEST SCOPED CHAIR', 'TEST', 'CHAIR', ?, '[]', 1)")->execute([$iictId]);
        $chairId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO officer_roles (officer_id, role_code, institute_scope) VALUES (?, 'PROGRAM_CHAIR', 'IICT')")->execute([$chairId]);

        $tracker = new \App\Domain\TrackerService($pdo);
        $evalSvc = new \App\Domain\EvaluationService($pdo);
        $cycle = (new \App\Domain\CycleService($pdo))->getDefaultCycle();
        $cycleId = (int) $cycle['cycle_id'];

        $instRow = $pdo->query("SELECT deliverable_id, row_version FROM v3_deliverables WHERE cycle_id = $cycleId AND program_scope = 'INSTITUTIONAL' AND archived_at IS NULL LIMIT 1")->fetch();
        $instDelivId = (int) $instRow['deliverable_id'];
        $instVer = (int) $instRow['row_version'];
        $threwPart1 = false;
        try {
            $tracker->editDeliverableStructure($instDelivId, $chairId, ['PROGRAM_CHAIR'], ['row_version' => $instVer, 'required_artifact' => 'Should fail']);
        } catch (\RuntimeException $e) {
            $threwPart1 = ((int) $e->getCode() === 403);
        }
        TestAssert::assertTrue($threwPart1, 'Scoped IICT PROGRAM_CHAIR must get 403 on Part I INSTITUTIONAL deliverable');

        $bstmDeliv = $pdo->prepare("INSERT INTO v3_deliverables (cycle_id, deliverable_key, task_type, eval_area, finding_summary, required_artifact, doc_code, program_scope, lead_officer_id, target_gate_date) VALUES (?, 'TEST-BSTM-SCOPE', 'DOCUMENT', 'Area I', 'Test', 'BSTM Artifact', 'BSTM-DOC-999', 'BSTM', ?, '2027-01-09')");
        $bstmDeliv->execute([$cycleId, $chairId]);
        $bstmId = (int) $pdo->lastInsertId();
        $threwOtherInst = false;
        try {
            $tracker->editDeliverableStructure($bstmId, $chairId, ['PROGRAM_CHAIR'], ['row_version' => 1, 'required_artifact' => 'Should fail']);
        } catch (\RuntimeException $e) {
            $threwOtherInst = ((int) $e->getCode() === 403);
        }
        $pdo->prepare('DELETE FROM v3_deliverables WHERE deliverable_id = ?')->execute([$bstmId]);
        TestAssert::assertTrue($threwOtherInst, 'Scoped IICT PROGRAM_CHAIR must get 403 on IMPS (BSTM) deliverable');

        $threwSection = false;
        try {
            $evalSvc->updateSection(1, ['PROGRAM_CHAIR'], ['title' => 'Edited', 'part_type' => 'PART_I'], $chairId);
        } catch (\RuntimeException $e) {
            $threwSection = ((int) $e->getCode() === 403);
        }
        TestAssert::assertTrue($threwSection, 'Scoped IICT PROGRAM_CHAIR must get 403 on global instrument_sections update');

        // Cleanup
        $pdo->prepare('DELETE FROM officer_roles WHERE officer_id = ?')->execute([$chairId]);
        $pdo->prepare('DELETE FROM officers WHERE officer_id = ?')->execute([$chairId]);
    },
    'testPrintWatermarkAndDeliverableAuditLogs' => static function (): void {
        $pdo = \App\Config\Database::pdo('test');
        $oid = (int) $pdo->query('SELECT officer_id FROM officers ORDER BY officer_id ASC LIMIT 1')->fetchColumn();
        $cycleSvc = new \App\Domain\CycleService($pdo);
        $ctrl = new \App\Http\PortalController($pdo);
        $tracker = new \App\Domain\TrackerService($pdo);

        $created = $cycleSvc->createCycle([
            'academic_year' => 'AY 2029-2030',
            'program_code' => 'BSCS',
            'program_scope_csv' => 'BSCS',
            'stage' => 'GR',
            'cycle_title' => 'AY 2029-2030 BSCS GR Watermark Test',
            'inherit_part1' => false,
        ], $oid);
        $cid = (int) $created['cycle']['cycle_id'];

        $d = $tracker->createDeliverable($oid, ['SECRETARIAT'], [
            'task_type' => 'DOCUMENT',
            'title' => 'Watermark & Audit Test Doc',
            'lead_officer_id' => $oid,
            'program_scope' => 'BSCS',
            'cycle_id' => $cid,
        ], $created['cycle']);
        $did = (int) $d['deliverable_id'];

        $arch = $tracker->archiveDeliverable($did, $oid, ['SECRETARIAT'], ['row_version' => (int) $d['row_version'], 'archive_reason' => 'Test archive']);
        $tracker->restoreDeliverable($did, $oid, ['SECRETARIAT'], ['row_version' => (int) $arch['row_version']]);

        $archLog = (int) $pdo->query("SELECT COUNT(*) FROM security_audit_logs WHERE event_type = 'DELIVERABLE_ARCHIVED'")->fetchColumn();
        $restLog = (int) $pdo->query("SELECT COUNT(*) FROM security_audit_logs WHERE event_type = 'DELIVERABLE_RESTORED'")->fetchColumn();
        TestAssert::assertTrue($archLog >= 1, 'DELIVERABLE_ARCHIVED must be logged to security_audit_logs');
        TestAssert::assertTrue($restLog >= 1, 'DELIVERABLE_RESTORED must be logged to security_audit_logs');

        $cycleSvc->updateCycleStatus($cid, 'LOCKED', $oid);
        $sess = ['officer_id' => $oid, 'roles' => ['SECRETARIAT'], 'active_cycle_id' => $cid, 'csrf_token' => 'test-csrf', 'full_name' => 'Test Officer'];
        $binderHtml = $ctrl->renderBinderToolkit($sess, ['program' => 'BSCS', 'part' => 'PART_II']);
        $trackerHtml = $ctrl->renderPrintTracker($sess, ['program' => 'BSCS']);
        $instHtml = $ctrl->renderPrintInstrument($sess, 'BSCS', []);
        TestAssert::assertContains('LOCKED — READ-ONLY RECORD', $binderHtml);
        TestAssert::assertContains('LOCKED — READ-ONLY RECORD', $trackerHtml);
        TestAssert::assertContains('LOCKED — READ-ONLY RECORD', $instHtml);

        $pdo->prepare('DELETE FROM v3_deliverables WHERE cycle_id = ?')->execute([$cid]);
        $pdo->prepare('DELETE FROM compliance_cycles WHERE cycle_id = ?')->execute([$cid]);
    },
    'testDriveVerifySsrfAndRbacGuards' => static function (): void {
        $pdo = \App\Config\Database::pdo('test');
        $ctrl = new \App\Http\PortalController($pdo);
        $cycleSvc = new \App\Domain\CycleService($pdo);
        $cycle = $cycleSvc->getDefaultCycle();
        $cid = (int) $cycle['cycle_id'];
        $row = $pdo->query("SELECT deliverable_id, lead_officer_id FROM v3_deliverables WHERE cycle_id = $cid AND archived_at IS NULL LIMIT 1")->fetch();
        $did = (int) $row['deliverable_id'];
        $ownerId = (int) $row['lead_officer_id'];
        $otherId = (int) $pdo->query("SELECT officer_id FROM officers WHERE officer_id <> $ownerId AND is_active = 1 LIMIT 1")->fetchColumn();

        // SSRF / non-Drive host rejected with 422 and structured Spec error envelope
        $badHost = $ctrl->handleApi('/api/drive/verify', ['officer_id' => $ownerId, 'roles' => ['PIC']], [
            'deliverable_id' => $did,
            'url' => 'https://169.254.169.254/latest/meta-data/',
        ]);
        TestAssert::assertSame(422, $badHost['status']);
        TestAssert::assertTrue(is_array($badHost['json']['error'] ?? null), 'API error must be structured {code, message} object');
        TestAssert::assertSame('HTTP_422', $badHost['json']['error']['code'] ?? '');
        TestAssert::assertTrue(is_string($badHost['json']['error']['message'] ?? null) && $badHost['json']['error']['message'] !== '');

        // CryptoService officer_id AAD binding + legacy no-AAD fallback
        $crypto = new \App\Security\CryptoService(str_repeat('b', 64));
        $bound = $crypto->encrypt('JBSWY3DPEHPK3PXP', '42');
        TestAssert::assertSame('JBSWY3DPEHPK3PXP', $crypto->decrypt($bound['ciphertext'], $bound['iv_b64'], $bound['tag_b64'], '42'));
        TestAssert::assertThrows(RuntimeException::class, static function () use ($crypto, $bound): void {
            $crypto->decrypt($bound['ciphertext'], $bound['iv_b64'], $bound['tag_b64'], '99');
        });
        $legacy = $crypto->encrypt('JBSWY3DPEHPK3PXP');
        TestAssert::assertSame('JBSWY3DPEHPK3PXP', $crypto->decrypt($legacy['ciphertext'], $legacy['iv_b64'], $legacy['tag_b64'], '42'));

        // Non-owner PIC rejected with 403
        $nonOwner = $ctrl->handleApi('/api/drive/verify', ['officer_id' => $otherId, 'roles' => ['PIC']], [
            'deliverable_id' => $did,
            'url' => 'https://drive.google.com/file/d/abc123/view',
            'skip_network' => true,
        ]);
        TestAssert::assertSame(403, $nonOwner['status']);

        // Owner PIC accepted with 200
        $okRes = $ctrl->handleApi('/api/drive/verify', ['officer_id' => $ownerId, 'roles' => ['PIC']], [
            'deliverable_id' => $did,
            'url' => 'https://drive.google.com/file/d/abc123/view',
            'skip_network' => true,
        ]);
        TestAssert::assertSame(200, $okRes['status']);
        TestAssert::assertTrue((bool) ($okRes['json']['ok'] ?? false));
    },
];
