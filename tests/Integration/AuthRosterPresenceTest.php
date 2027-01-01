<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\PresenceService;
use App\Security\AuthService;
use App\Security\CryptoService;
use App\Security\RateLimiter;
use App\Security\SessionManager;
use App\Security\TotpService;
use App\Security\Rbac;

return [
    'AuthRosterPresenceTest::testTotpGateRbacReadOnlyPingAndPresenceWindow' => static function (): void {
        $pdo = Database::pdo('test');

        TestAssert::assertTrue(Rbac::isSteeringCommittee(['PRESIDENT_BOT']), 'PRESIDENT_BOT must be Steering Committee');
        TestAssert::assertTrue(Rbac::isSteeringCommittee(['BOT_MEMBER']), 'BOT_MEMBER must be Steering Committee');
        TestAssert::assertTrue(Rbac::isSteeringCommittee(['CHAIRPERSON']), 'CHAIRPERSON must be Steering Committee');
        TestAssert::assertFalse(Rbac::isSteeringCommittee(['PIC']), 'PIC must not be Steering Committee');

        $officerId = (int) $pdo->query("SELECT officer_id FROM officers WHERE is_active = 1 LIMIT 1")->fetchColumn();
        TestAssert::assertTrue($officerId > 0, 'Seeded active officer must exist');

        $sessions = new SessionManager($pdo);
        $now = time();
        $created = $sessions->create($officerId, '127.0.0.1', 'V4TestAgent', $now, 'PENDING_SETUP');

        $ro = $sessions->validateReadOnly($created['plain_token'], $now + 120);
        TestAssert::assertTrue($ro !== null, 'validateReadOnly must return active session');
        TestAssert::assertSame('PENDING_SETUP', $ro['totp_state'], 'totp_state must persist');
        TestAssert::assertSame(null, $ro['step_up_age_seconds'], 'step_up_verified_at must be NULL on PENDING_SETUP');

        $idleAfterRo = (string) $pdo->query(
            'SELECT idle_expires_at FROM auth_sessions WHERE session_id = ' . (int) $ro['session_id']
        )->fetchColumn();
        TestAssert::assertSame(
            gmdate('Y-m-d H:i:s', $now + SessionManager::IDLE_SECONDS),
            $idleAfterRo,
            'validateReadOnly must NOT extend idle_expires_at'
        );

        // Presence ping & 45s window
        $presence = new PresenceService($pdo);
        $presence->ping((int) $ro['session_id'], $officerId, '/tracker', $now);
        $active = $presence->listActiveViewers('/tracker', $now + 30);
        TestAssert::assertSame(1, count($active), 'Viewer seen 30s ago must appear');

        $stale = $presence->listActiveViewers('/tracker', $now + 46);
        TestAssert::assertSame(0, count($stale), 'Viewer seen 46s ago must be excluded');

        $presence->ping((int) $ro['session_id'], $officerId, '/tracker', $now + 50);
        $presence->clearSessionPresence((int) $ro['session_id']);
        TestAssert::assertSame(0, count($presence->listActiveViewers('/tracker', $now + 51)), 'Logout must clear session presence');

        $sessions->revokeByToken($created['plain_token']);

        // Password-only login method check
        $auth = new AuthService($pdo, new CryptoService(str_repeat('a', 64)), new TotpService(), new RateLimiter($pdo));
        TestAssert::assertTrue(method_exists($auth, 'loginPasswordOnly'), 'AuthService::loginPasswordOnly must exist');
    },
    'AuthRosterPresenceTest::testSuperAdminTotpPolicyConfigurationAndOptionalDefault' => static function (): void {
        $pdo = Database::pdo('test');

        $crypto = new CryptoService(\App\Config\Env::get('APP_ENCRYPTION_KEY'));
        $totp = new TotpService();
        $limiter = new RateLimiter($pdo);
        $auth = new AuthService($pdo, $crypto, $totp, $limiter);
        $rosterRepo = new \App\Domain\RosterRepository($pdo);
        $rosterCtrl = new \App\Http\RosterAdminController($rosterRepo, $auth);

        TestAssert::assertTrue(Rbac::isSuperAdmin(['MIS_ADMIN']), 'MIS_ADMIN must be Super Admin');
        TestAssert::assertTrue(Rbac::isSuperAdmin(['SUPER_ADMIN']), 'SUPER_ADMIN must be Super Admin');
        TestAssert::assertFalse(Rbac::isSuperAdmin(['CHAIRPERSON']), 'CHAIRPERSON must not be Super Admin');
        TestAssert::assertFalse(Rbac::isSuperAdmin(['PIC']), 'PIC must not be Super Admin');

        // Default mode: super_admin_only
        TestAssert::assertSame('super_admin_only', $auth->getTotpEnforcementMode(), 'Default TOTP mode must be super_admin_only');
        TestAssert::assertTrue($auth->isTotpRequiredForRoles(['MIS_ADMIN']), 'Super Admin must require TOTP');
        TestAssert::assertFalse($auth->isTotpRequiredForRoles(['CHAIRPERSON']), 'Steering non-super-admin must be optional by default');
        TestAssert::assertFalse($auth->isTotpRequiredForRoles(['PIC']), 'PIC must be optional by default');

        // Non-Super-Admin can activate WITHOUT TOTP under default mode
        $adminId = (int) $pdo->query("SELECT officer_id FROM officer_roles WHERE role_code = 'MIS_ADMIN' LIMIT 1")->fetchColumn();
        $picRow = $rosterRepo->findOfficerByName('CARANDANG, PEARL');
        TestAssert::assertTrue($picRow !== null, 'Seeded PIC must exist');
        $picId = (int) $picRow['officer_id'];
        $pdo->prepare('UPDATE officers SET is_active = 1 WHERE officer_id = ?')->execute([$picId]);
        $pdo->prepare('DELETE FROM auth_totp_secrets WHERE officer_id = ?')->execute([$picId]);

        $tok = $auth->issueToken($picId, 'pearl.optional.totp@gmail.com', 'ACTIVATE', $adminId, 3600, '127.0.0.1');
        $authCtrl = new \App\Http\AuthController($pdo, $auth, new SessionManager($pdo), $totp, $crypto);
        $actPage = $authCtrl->showActivate($tok);
        TestAssert::assertTrue(!str_contains($actPage['html'], 'totp-secret'), 'Optional activation page must not render TOTP QR/secret');
        TestAssert::assertTrue(!str_contains($actPage['html'], 'name="totp_code"'), 'Optional activation page must not render TOTP input');
        $act = $auth->completeActivation($tok, 'OptionalTotpPass!2027', '', '127.0.0.1');
        TestAssert::assertSame([], $act['recovery_codes'], 'Optional password-only activation should not mint recovery codes');

        $loginOpt = $auth->loginPasswordOnly('pearl.optional.totp@gmail.com', 'OptionalTotpPass!2027', '127.0.0.1');
        TestAssert::assertSame('SKIPPED_PIC', $loginOpt['totp_state'], 'Non-Super-Admin without TOTP should skip forced TOTP setup by default');

        // Non-Super-Admin cannot access or change TOTP policy
        TestAssert::assertThrows(RuntimeException::class, static function () use ($rosterCtrl, $picId): void {
            $rosterCtrl->handleTotpPolicy([
                'officer_id' => $picId,
                'csrf_token' => 'tok',
                'roles' => ['CHAIRPERSON'],
                'step_up_age_seconds' => 10,
            ], ['_csrf' => 'tok', 'totp_enforcement_mode' => 'all_users'], '127.0.0.1');
        });

        $chairRosterHtml = $rosterCtrl->showRoster([
            'officer_id' => $picId,
            'csrf_token' => 'tok',
            'full_name' => 'Chair User',
            'roles' => ['CHAIRPERSON'],
            'step_up_age_seconds' => 10,
        ]);
        TestAssert::assertTrue(!str_contains($chairRosterHtml, '/roster/totp-policy'), 'Non-Super-Admin must not see TOTP policy form');

        // Super Admin sees TOTP policy form and can update it
        $adminRosterHtml = $rosterCtrl->showRoster([
            'officer_id' => $adminId,
            'csrf_token' => 'tok',
            'full_name' => 'Super Admin',
            'roles' => ['MIS_ADMIN'],
            'step_up_age_seconds' => 10,
        ]);
        TestAssert::assertContains('/roster/totp-policy', $adminRosterHtml, 'Super Admin must see TOTP policy form');

        $res = $rosterCtrl->handleTotpPolicy([
            'officer_id' => $adminId,
            'csrf_token' => 'tok',
            'full_name' => 'Super Admin',
            'roles' => ['MIS_ADMIN'],
            'step_up_age_seconds' => 10,
        ], ['_csrf' => 'tok', 'totp_enforcement_mode' => 'all_users'], '127.0.0.1');
        TestAssert::assertSame(200, $res['status']);
        TestAssert::assertSame('all_users', $auth->getTotpEnforcementMode());
        TestAssert::assertTrue($auth->isTotpRequiredForRoles(['PIC']), 'Under all_users, PIC must require TOTP');

        // Reset back to default super_admin_only
        $auth->setTotpEnforcementMode('super_admin_only', $adminId, '127.0.0.1');
    },
];
