<?php

declare(strict_types=1);

use App\Http\LayoutView;

return [
    'GuidedUxTest::testCaseStepBarScreenGuideAndPlainEnglishNav' => static function (): void {
        $guide = LayoutView::screenGuide(
            'Check School Permits',
            'Upload and verify your SEC registration, lease or title, occupancy permit, and President signatory.',
            'Next Step: Add a Program',
            '/applications'
        );
        TestAssert::assertContains('Screen Guide:', $guide);
        TestAssert::assertContains('Next Step: Add a Program', $guide);

        $_SERVER['REQUEST_URI'] = '/tracker';
        $page = LayoutView::render('Per-Person Tracker', $guide, [
            'csrf_token' => 'tok',
            'full_name' => 'Test User',
            'roles' => ['CHAIRPERSON'],
            'step_up_age_seconds' => null,
        ]);
        TestAssert::assertContains('Dashboard', $page);
        TestAssert::assertContains('Per-Person Tracker', $page);
        TestAssert::assertContains('Evaluation Tool', $page);
        TestAssert::assertContains('Officer Roster', $page);
        TestAssert::assertContains('sidebar-active', $page);
        TestAssert::assertContains('aria-current="page"', $page);
        TestAssert::assertContains('active-viewers-bar', $page);
        TestAssert::assertContains('<span class="nowrap">Hard-Stop</span>', $page);

        $pdo = \App\Config\Database::pdo('test');
        $crypto = new \App\Security\CryptoService(\App\Config\Env::get('APP_ENCRYPTION_KEY'));
        $totp = new \App\Security\TotpService();
        $authSvc = new \App\Security\AuthService($pdo, $crypto, $totp, new \App\Security\RateLimiter($pdo));
        $auth = new \App\Http\AuthController($pdo, $authSvc, new \App\Security\SessionManager($pdo), $totp, $crypto);
        $loginHtml = $auth->showLogin();
        TestAssert::assertContains('data-toggle-pw="password"', $loginHtml);
        TestAssert::assertContains('aria-pressed="false"', $loginHtml);

        $rosterCtrl = new \App\Http\RosterAdminController(new \App\Domain\RosterRepository($pdo), $authSvc);
        $rosterHtml = $rosterCtrl->showRoster([
            'officer_id' => 1,
            'csrf_token' => 'tok',
            'full_name' => 'Test User',
            'roles' => ['CHAIRPERSON'],
            'step_up_age_seconds' => 30,
        ]);
        TestAssert::assertContains('id="rf-empty-row"', $rosterHtml);
        TestAssert::assertContains('id="rf-live-count"', $rosterHtml);
    },
];
