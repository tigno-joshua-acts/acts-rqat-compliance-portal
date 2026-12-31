<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config\Database;
use App\Config\Env;
use App\Domain\ApplicationIntakeService;
use App\Domain\ArtifactVaultService;
use App\Domain\HygieneScannerService;
use App\Domain\InstitutionGovernanceService;
use App\Domain\InstrumentEngineService;
use App\Domain\PsgCatalogService;
use App\Domain\RosterRepository;
use App\Http\AuthController;
use App\Http\GovernanceController;
use App\Http\InstrumentController;
use App\Http\LayoutView;
use App\Http\RosterAdminController;
use App\Http\VaultController;
use App\Security\AuthService;
use App\Security\CryptoService;
use App\Security\HttpGuard;
use App\Security\RateLimiter;
use App\Security\SessionManager;
use App\Security\TotpService;

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (PHP_SAPI === 'cli-server') {
    $baseDir = realpath(__DIR__);
    $staticFile = realpath(__DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $uriPath));
    if ($uriPath !== '/' && $baseDir !== false && $staticFile !== false
        && str_starts_with($staticFile, $baseDir . DIRECTORY_SEPARATOR) && is_file($staticFile)) {
        return false;
    }
}

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
HttpGuard::emitSecurityHeaders($isHttps);
$isApi = str_starts_with($uriPath, '/api/');

try {
    $host = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
    $env = getenv('APP_ENV') ?: match ($host) {
        'tst.rqat.actscolleges.edu.ph' => 'tst',
        'prod.rqat.actscolleges.edu.ph', 'rqat.actscolleges.edu.ph' => 'prod',
        default => null,
    };
    Env::load($env);
    $pdo = Database::pdo($env);
    $crypto = new CryptoService(Env::get('APP_ENCRYPTION_KEY'));
    $totp = new TotpService();
    $auth = new AuthService($pdo, $crypto, $totp, new RateLimiter($pdo));
    $sessions = new SessionManager($pdo);
    $roster = new RosterRepository($pdo);
    $gov = new InstitutionGovernanceService($pdo);
    $intake = new ApplicationIntakeService($pdo);
    $psgCatalog = new PsgCatalogService($pdo);
    $instrumentEngine = new InstrumentEngineService($pdo);
    $vaultService = new ArtifactVaultService($pdo, new HygieneScannerService());

    $authCtrl = new AuthController($pdo, $auth, $sessions, $totp, $crypto);
    $rosterCtrl = new RosterAdminController($roster, $auth);
    $rollupSvc = new App\Domain\ComplianceRollupService($pdo, $instrumentEngine);
    $gdriveSyncSvc = new App\Domain\GDriveSyncService($pdo);
    $govCtrl = new GovernanceController($gov, $intake, $roster, $rollupSvc, $pdo, $gdriveSyncSvc);
    $instCtrl = new InstrumentController($instrumentEngine, $psgCatalog, $intake, $rollupSvc, new App\Domain\InstrumentXlsxExporter());
    $myTasksCtrl = new App\Http\MyTasksController($pdo);
    $vaultCtrl = new VaultController($vaultService, $intake);
    $currSvc = new App\Domain\CurriculumService($pdo);
    $utilSvc = new App\Domain\UtilizationService($pdo);
    $obeIprSvc = new App\Domain\ObeIprService($pdo);
    $currCtrl = new App\Http\CurriculumController($currSvc, $utilSvc, $obeIprSvc, $intake);
    $leadFacSvc = new App\Domain\LeadershipFacultyService($pdo);
    $loadInvSvc = new App\Domain\LoadInventoryService($pdo);
    $libLabSvc = new App\Domain\LibraryLabCalculatorService($pdo);
    $calcCtrl = new App\Http\CalculatorController($leadFacSvc, $loadInvSvc, $libLabSvc, $intake);
    $wfSvc = new App\Domain\CommitteeWorkflowService($pdo);
    $expSvc = new App\Domain\GovernanceExpiryService($pdo);
    $wfCtrl = new App\Http\WorkflowController($wfSvc, $expSvc, $intake);
    $rmSvc = new App\Domain\GrRoadmapService($pdo);
    $rmCtrl = new App\Http\RoadmapController($rmSvc, $intake);
    $capaSvc = new App\Domain\CapaResubmissionService($pdo, new App\Domain\HygieneScannerService());
    $capaCtrl = new App\Http\CapaController($capaSvc, $intake);
    $wbSvc = new App\Domain\DeliverableWorkbenchService($pdo);
    $wbCtrl = new App\Http\WorkbenchController($wbSvc, $gdriveSyncSvc);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Browser');

    $rawCookie = isset($_COOKIE[SessionManager::COOKIE_NAME]) ? (string) $_COOKIE[SessionManager::COOKIE_NAME] : '';
    $session = $rawCookie !== ''
        ? ($uriPath === '/api/presence/ping' ? $sessions->validateReadOnly($rawCookie) : $sessions->validateAndTouch($rawCookie))
        : null;

    if ($uriPath === '/login') {
        if ($method === 'POST') {
            $res = $authCtrl->handleLogin($_POST, $ip, $ua, $isHttps);
            if (isset($res['redirect'])) {
                header('Location: ' . $res['redirect'], true, (int) $res['status']);
                exit;
            }
            http_response_code((int) $res['status']);
            echo $res['html'];
            exit;
        }
        echo $authCtrl->showLogin();
        exit;
    }

    if ($uriPath === '/activate') {
        if ($method === 'POST') {
            $res = $authCtrl->handleActivate($_POST, $ip);
            http_response_code((int) $res['status']);
            echo $res['html'];
            exit;
        }
        $res = $authCtrl->showActivate((string) ($_GET['token'] ?? ''));
        http_response_code((int) $res['status']);
        echo $res['html'];
        exit;
    }

    if ($uriPath === '/recover') {
        if ($method === 'POST') {
            $res = $authCtrl->handleRecover($_POST, $ip);
            http_response_code((int) $res['status']);
            echo $res['html'];
            exit;
        }
        echo $authCtrl->showRecover((string) ($_GET['token'] ?? ''));
        exit;
    }

    if ($session === null) {
        if ($isApi) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        if ($method === 'GET') {
            header('Location: /login', true, 303);
            exit;
        }
        http_response_code(401);
        echo LayoutView::render('Unauthorized', '<div class="card"><div class="alert alert-err">Authentication required.</div></div>');
        exit;
    }

    if ($uriPath === '/logout' && $method === 'POST') {
        HttpGuard::requireCsrf($session, isset($_POST['_csrf']) ? (string) $_POST['_csrf'] : null);
        (new \App\Domain\V4PresenceService($pdo))->clearSessionPresence((int) $session['session_id']);
        $sessions->revokeByToken($rawCookie);
        setcookie(SessionManager::COOKIE_NAME, '', SessionManager::cookieOptions($isHttps, -3600));
        header('Location: /login', true, 303);
        exit;
    }

    // V4 TOTP Gate enforcement
    $totpState = (string) ($session['totp_state'] ?? 'VERIFIED');
    if ($totpState === 'SKIPPED_PIC' && \App\Security\V4Rbac::isSteeringCommittee($session['roles'] ?? [])) {
        $sessions->updateTotpState((int) $session['session_id'], 'PENDING_SETUP', false);
        $totpState = 'PENDING_SETUP';
    }
    if ($uriPath === '/verify-totp') {
        if ($method === 'POST') {
            $res = $authCtrl->handleVerifyTotp($session, $_POST, $ip);
            if (isset($res['redirect'])) {
                header('Location: ' . $res['redirect'], true, (int) $res['status']);
                exit;
            }
            http_response_code((int) $res['status']);
            echo $res['html'];
            exit;
        }
        echo $authCtrl->showVerifyTotp($session);
        exit;
    }
    if ($uriPath === '/setup-totp') {
        if ($method === 'POST') {
            $res = $authCtrl->handleSetupTotp($session, $_POST, $ip);
            if (isset($res['redirect'])) {
                header('Location: ' . $res['redirect'], true, (int) $res['status']);
                exit;
            }
            http_response_code((int) $res['status']);
            echo $res['html'];
            exit;
        }
        echo $authCtrl->showSetupTotp($session);
        exit;
    }
    if (in_array($totpState, ['PENDING_VERIFY', 'PENDING_SETUP'], true)) {
        if ($isApi) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Two-factor verification required.', 'totp_state' => $totpState]);
            exit;
        }
        $gateTarget = $totpState === 'PENDING_VERIFY' ? '/verify-totp' : '/setup-totp';
        header('Location: ' . $gateTarget, true, 303);
        exit;
    }

    if ($uriPath === '/step-up') {
        if ($method === 'POST') {
            $res = $authCtrl->handleStepUp($session, $_POST);
            if (isset($res['redirect'])) {
                header('Location: ' . $res['redirect'], true, (int) $res['status']);
                exit;
            }
            http_response_code((int) $res['status']);
            echo $res['html'];
            exit;
        }
        echo $authCtrl->showStepUp($session);
        exit;
    }

    $send = static function (array $res): void {
        http_response_code((int) $res['status']);
        echo $res['html'];
    };

    $v4Ctrl = new \App\Http\V4PortalController($pdo);

    if ($isApi && $method === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        $rawBody = file_get_contents('php://input', false, null, 0, 65537);
        if (is_string($rawBody) && strlen($rawBody) > 65536) {
            http_response_code(413);
            echo json_encode(['ok' => false, 'error' => 'Request payload too large.']);
            exit;
        }
        $input = $_POST;
        if (is_string($rawBody) && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Malformed JSON payload.']);
                exit;
            }
            $input = $decoded;
        }
        try {
            HttpGuard::requireCsrf($session, isset($input['_csrf']) ? (string) $input['_csrf'] : ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null));
        } catch (\Throwable $e) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token.']);
            exit;
        }
        $apiRes = $v4Ctrl->handleApi($uriPath, $session, $input);
        http_response_code((int) $apiRes['status']);
        echo json_encode($apiRes['json']);
        exit;
    }

    if ($uriPath === '/' || $uriPath === '') {
        echo $v4Ctrl->showDashboard($session);
        exit;
    }
    if ($uriPath === '/tracker') {
        echo $v4Ctrl->showTracker($session, $_GET);
        exit;
    }
    if ($uriPath === '/evaluation-tool') {
        echo $v4Ctrl->showEvaluationTool($session, $_GET);
        exit;
    }
    if ($uriPath === '/criterion') {
        echo $v4Ctrl->showCriterionWorkbench($session, $_GET);
        exit;
    }

    // Clean redirects for retired V3 GET routes (preserving /instrument/export-xlsx & /instrument/export-pdf)
    if ($method === 'GET' && in_array($uriPath, ['/workbench', '/my-tasks', '/capa', '/vault', '/workflow'], true)) {
        header('Location: /tracker', true, 302);
        exit;
    }
    if ($method === 'GET' && in_array($uriPath, ['/instrument', '/institution', '/applications', '/curriculum', '/calculators', '/roadmap', '/psg-catalog'], true)) {
        header('Location: /evaluation-tool', true, 302);
        exit;
    }

    if ($uriPath === '/_v3_legacy_home') {
        echo $govCtrl->showOverview($session);
    } elseif ($uriPath === '/institution' && $method === 'GET') {
        echo $govCtrl->showInstitution($session);
    } elseif ($uriPath === '/institution/profile' && $method === 'POST') {
        $send($govCtrl->handleProfilePost($session, $_POST));
    } elseif ($uriPath === '/institution/permit' && $method === 'POST') {
        $send($govCtrl->handlePermitPost($session, $_POST));
    } elseif ($uriPath === '/applications' && $method === 'GET') {
        echo $govCtrl->showApplications($session);
    } elseif ($uriPath === '/applications' && $method === 'POST') {
        $send($govCtrl->handleCreateApplication($session, $_POST));
    } elseif ($uriPath === '/applications/payment' && $method === 'POST') {
        $send($govCtrl->handlePaymentPost($session, $_POST));
    } elseif ($uriPath === '/roster' && $method === 'GET') {
        echo $rosterCtrl->showRoster($session);
    } elseif ($uriPath === '/roster/create' && $method === 'POST') {
        $send($rosterCtrl->handleCreateUser($session, $_POST, $ip));
    } elseif ($uriPath === '/roster/invite' && $method === 'POST') {
        $send($rosterCtrl->handleInvite($session, $_POST, $ip));
    } elseif ($uriPath === '/roster/reset-code' && $method === 'POST') {
        $send($rosterCtrl->handleResetCode($session, $_POST, $ip));
    } elseif ($uriPath === '/roster/deactivate' && $method === 'POST') {
        $send($rosterCtrl->handleDeactivate($session, $_POST, $ip));
    } elseif ($uriPath === '/roster/roles' && $method === 'POST') {
        $send($rosterCtrl->handleRoles($session, $_POST));
    } elseif ($uriPath === '/my-tasks' && $method === 'GET') {
        echo $myTasksCtrl->showMyTasks($session);
    } elseif ($uriPath === '/workbench' && $method === 'GET') {
        echo $wbCtrl->showWorkbench($session, $_GET);
    } elseif ($uriPath === '/workbench/update' && $method === 'POST') {
        $send($wbCtrl->handleUpdate($session, $_POST));
    } elseif ($uriPath === '/workbench/signoff' && $method === 'POST') {
        $send($wbCtrl->handleSignOff($session, $_POST));
    } elseif ($uriPath === '/workbench/sync-drive' && $method === 'POST') {
        $send($wbCtrl->handleSyncDrive($session, $_POST));
    } elseif ($uriPath === '/tracker/print' && $method === 'GET') {
        echo $v4Ctrl->renderPrintTracker($session, $_GET);
    } elseif ($uriPath === '/instrument' && $method === 'GET') {
        echo $instCtrl->showInstrument($session, (int) ($_GET['application_id'] ?? 0));
    } elseif ($uriPath === '/instrument/print' && $method === 'GET') {
        echo $v4Ctrl->renderPrintInstrument($session, (string) ($_GET['program'] ?? 'BSCS'));
    } elseif ($uriPath === '/instrument/transmittal' && $method === 'GET') {
        echo $instCtrl->showTransmittalManifest($session, $pdo);
    } elseif ($uriPath === '/instrument/row' && $method === 'POST') {
        $send($instCtrl->handleRowPost($session, $_POST));
    } elseif ($uriPath === '/instrument/rows' && $method === 'POST') {
        $send($instCtrl->handleBatchRowsPost($session, $_POST));
    } elseif ($uriPath === '/instrument/blocker' && $method === 'POST') {
        $send($instCtrl->handleBlockerPost($session, $_POST));
    } elseif ($uriPath === '/instrument/supplemental' && $method === 'POST') {
        $send($instCtrl->handleSupplementalPost($session, $_POST));
    } elseif ($uriPath === '/instrument/lead' && $method === 'POST') {
        $send($instCtrl->handleLeadPost($session, $_POST));
    } elseif ($uriPath === '/psg-catalog' && $method === 'GET') {
        echo $instCtrl->showPsgCatalog($session);
    } elseif ($uriPath === '/psg-catalog' && $method === 'POST') {
        $send($instCtrl->handlePsgPost($session, $_POST));
    } elseif ($uriPath === '/vault' && $method === 'GET') {
        echo $vaultCtrl->showVault($session);
    } elseif ($uriPath === '/vault/register' && $method === 'POST') {
        $send($vaultCtrl->handleRegister($session, $_POST));
    } elseif ($uriPath === '/vault/generate' && $method === 'POST') {
        $send($vaultCtrl->handleGenerate($session, $_POST));
    } elseif ($uriPath === '/vault/upload' && $method === 'POST') {
        $send($vaultCtrl->handleUpload($session, $_POST, $_FILES));
    } elseif ($uriPath === '/vault/release' && $method === 'POST') {
        $send($vaultCtrl->handleRelease($session, $_POST, $_FILES));
    } elseif ($uriPath === '/curriculum' && $method === 'GET') {
        echo $currCtrl->showWorkspace($session, (int) ($_GET['application_id'] ?? 0));
    } elseif ($uriPath === '/curriculum/courses' && $method === 'POST') {
        $send($currCtrl->handleCoursePost($session, $_POST));
    } elseif ($uriPath === '/curriculum/utilization' && $method === 'POST') {
        $send($currCtrl->handleUtilizationPost($session, $_POST));
    } elseif ($uriPath === '/curriculum/utilization/export' && $method === 'GET') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="room-utilization.csv"');
        echo $currCtrl->exportUtilizationCsv((int) ($_GET['application_id'] ?? 0));
    } elseif ($uriPath === '/curriculum/obtl' && $method === 'POST') {
        $send($currCtrl->handleObtlPost($session, $_POST));
    } elseif ($uriPath === '/curriculum/obe-ipr' && $method === 'POST') {
        $send($currCtrl->handleObeIprPost($session, $_POST));
    } elseif ($uriPath === '/calculators' && $method === 'GET') {
        echo $calcCtrl->showWorkspace($session, (int) ($_GET['application_id'] ?? 0));
    } elseif ($uriPath === '/calculators/leadership' && $method === 'POST') {
        $send($calcCtrl->handleLeadershipPost($session, $_POST));
    } elseif ($uriPath === '/calculators/faculty' && $method === 'POST') {
        $send($calcCtrl->handleFacultyPost($session, $_POST));
    } elseif ($uriPath === '/calculators/library-lab' && $method === 'POST') {
        $send($calcCtrl->handleLibraryLabPost($session, $_POST));
    } elseif ($uriPath === '/workflow' && $method === 'GET') {
        echo $wfCtrl->showWorkspace($session, (int) ($_GET['application_id'] ?? 0));
    } elseif ($uriPath === '/workflow/items' && $method === 'POST') {
        $send($wfCtrl->handleCreateItem($session, $_POST));
    } elseif ($uriPath === '/workflow/advance' && $method === 'POST') {
        $send($wfCtrl->handleAdvance($session, $_POST));
    } elseif ($uriPath === '/workflow/clearance' && $method === 'POST') {
        $send($wfCtrl->handleClearance($session, $_POST));
    } elseif ($uriPath === '/workflow/bot-expiry' && $method === 'POST') {
        $send($wfCtrl->handleBotExpiry($session, $_POST));
    } elseif ($uriPath === '/roadmap' && $method === 'GET') {
        echo $rmCtrl->showWorkspace($session, (int) ($_GET['application_id'] ?? 0));
    } elseif ($uriPath === '/roadmap/pre-issuance' && $method === 'POST') {
        $send($rmCtrl->handlePreIssuancePost($session, $_POST));
    } elseif ($uriPath === '/roadmap/gr-cqi' && $method === 'POST') {
        $send($rmCtrl->handleGrCqiPost($session, $_POST));
    } elseif ($uriPath === '/capa' && $method === 'GET') {
        echo $capaCtrl->showWorkspace($session, (int) ($_GET['application_id'] ?? 0), (int) ($_GET['evaluation_id'] ?? 0));
    } elseif ($uriPath === '/capa/evaluations' && $method === 'POST') {
        $send($capaCtrl->handleEvaluationPost($session, $_POST));
    } elseif ($uriPath === '/capa/findings' && $method === 'POST') {
        $send($capaCtrl->handleFindingPost($session, $_POST));
    } elseif ($uriPath === '/capa/gate-c' && $method === 'POST') {
        $send($capaCtrl->handleGateCPost($session, $_POST));
    } else {
        http_response_code(404);
        echo LayoutView::render('Not Found', '<div class="card"><h1>404 Not Found</h1></div>', $session);
    }
} catch (RuntimeException $e) {
    $code = in_array((int) $e->getCode(), [400, 401, 403, 404, 409, 422, 429], true) ? (int) $e->getCode() : 400;
    http_response_code($code);
    if ($isApi) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    } else {
        echo LayoutView::render('Request Blocked', '<div class="card"><div class="alert alert-err">' . LayoutView::e($e->getMessage()) . '</div></div>');
    }
} catch (Throwable) {
    http_response_code(500);
    if ($isApi) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'An unexpected error occurred.']);
    } else {
        echo LayoutView::render('Server Error', '<div class="card"><div class="alert alert-err">An unexpected error occurred.</div></div>');
    }
}
