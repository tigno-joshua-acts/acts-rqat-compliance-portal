<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\V4PresenceService;
use App\Security\AuthService;
use App\Security\CryptoService;
use App\Security\RateLimiter;
use App\Security\SessionManager;
use App\Security\TotpService;
use App\Security\V4Rbac;

return [
    'V4AuthRosterPresenceTest::testTotpGateRbacReadOnlyPingAndPresenceWindow' => static function (): void {
        $pdo = Database::pdo('test');

        TestAssert::assertTrue(V4Rbac::isSteeringCommittee(['PRESIDENT_BOT']), 'PRESIDENT_BOT must be Steering Committee');
        TestAssert::assertTrue(V4Rbac::isSteeringCommittee(['BOT_MEMBER']), 'BOT_MEMBER must be Steering Committee');
        TestAssert::assertTrue(V4Rbac::isSteeringCommittee(['CHAIRPERSON']), 'CHAIRPERSON must be Steering Committee');
        TestAssert::assertFalse(V4Rbac::isSteeringCommittee(['PIC']), 'PIC must not be Steering Committee');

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
        $presence = new V4PresenceService($pdo);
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
];
