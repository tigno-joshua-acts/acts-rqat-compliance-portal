<?php
declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $staticFile = __DIR__ . (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
    if (is_file($staticFile) && !str_ends_with(strtolower($staticFile), '.php')) {
        return false;
    }
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config\Database;
use App\Config\Env;
use App\Domain\RosterRepository;
use App\Http\AuthController;
use App\Http\LayoutView;
use App\Http\RosterAdminController;
use App\Http\PortalController;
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
    $allowedHostsRaw = trim(Env::get('APP_ALLOWED_HOSTS', ''));
    if ($allowedHostsRaw !== '' && $host !== '') {
        $allowedHosts = array_filter(array_map(static fn (string $h): string => strtolower(trim($h)), explode(',', $allowedHostsRaw)));
        if ($allowedHosts !== [] && !in_array($host, $allowedHosts, true)) {
            throw new RuntimeException('Invalid host header.', 400);
        }
    }
    $pdo = Database::pdo($env);
    $crypto = new CryptoService(Env::get('APP_ENCRYPTION_KEY'));
    $totp = new TotpService();
    $auth = new AuthService($pdo, $crypto, $totp, new RateLimiter($pdo));
    $sessions = new SessionManager($pdo);
    $roster = new RosterRepository($pdo);

    $authCtrl = new AuthController($pdo, $auth, $sessions, $totp, $crypto);
    $rosterCtrl = new RosterAdminController($roster, $auth);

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
        (new \App\Domain\PresenceService($pdo))->clearSessionPresence((int) $session['session_id']);
        $sessions->revokeByToken($rawCookie);
        setcookie(SessionManager::COOKIE_NAME, '', SessionManager::cookieOptions($isHttps, -3600));
        header('Location: /login', true, 303);
        exit;
    }

    // V4 TOTP Gate enforcement
    $totpState = (string) ($session['totp_state'] ?? 'VERIFIED');
    if ($totpState === 'SKIPPED_PIC' && $auth->isTotpRequiredForRoles($session['roles'] ?? [])) {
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

    $v4Ctrl = new PortalController($pdo);

    if ($isApi && $method === 'GET') {
        header('Content-Type: application/json; charset=utf-8');
        $apiRes = $v4Ctrl->handleGetApi($uriPath, $session, $_GET);
        http_response_code((int) $apiRes['status']);
        echo json_encode($apiRes['json']);
        exit;
    }

    if ($isApi && $method === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        $rawBody = file_get_contents('php://input', false, null, 0, 131073);
        if (is_string($rawBody) && strlen($rawBody) > 131072) {
            http_response_code(413);
            echo json_encode(['ok' => false, 'error' => ['code' => 'PAYLOAD_TOO_LARGE', 'message' => 'Request payload too large.']]);
            exit;
        }
        $input = $_POST;
        if (is_string($rawBody) && trim($rawBody) !== '') {
            try {
                $decoded = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => ['code' => 'MALFORMED_JSON', 'message' => 'Malformed JSON payload.']]);
                exit;
            }
            if (!is_array($decoded)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => ['code' => 'MALFORMED_JSON', 'message' => 'Malformed JSON payload.']]);
                exit;
            }
            $input = $decoded;
        }
        foreach ($input as $val) {
            if (is_array($val) && count($val) > 50) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => ['code' => 'ARRAY_LIMIT_EXCEEDED', 'message' => 'Array input exceeds 50-item limit.']]);
                exit;
            }
        }
        try {
            HttpGuard::requireCsrf($session, isset($input['_csrf']) ? (string) $input['_csrf'] : ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null));
        } catch (\Throwable $e) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => ['code' => 'CSRF_INVALID', 'message' => 'Invalid CSRF token.']]);
            exit;
        }
        $apiRes = $v4Ctrl->handleApi($uriPath, $session, $input);
        http_response_code((int) $apiRes['status']);
        echo json_encode($apiRes['json']);
        exit;
    }

    if ($uriPath === '/' || $uriPath === '') {
        echo $v4Ctrl->showDashboard($session, $_GET);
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
    if ($uriPath === '/cycles') {
        echo $v4Ctrl->showCycles($session, $_GET);
        exit;
    }
    if ($uriPath === '/criterion') {
        echo $v4Ctrl->showCriterionWorkbench($session, $_GET);
        exit;
    }

    // Clean redirects for retired V3 GET routes
    if ($method === 'GET' && in_array($uriPath, ['/workbench', '/my-tasks', '/capa', '/vault', '/workflow'], true)) {
        header('Location: /tracker', true, 302);
        exit;
    }
    if ($method === 'GET' && in_array($uriPath, ['/instrument', '/institution', '/applications', '/curriculum', '/calculators', '/roadmap', '/psg-catalog'], true)) {
        header('Location: /evaluation-tool', true, 302);
        exit;
    }

    if ($uriPath === '/roster' && $method === 'GET') {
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
    } elseif ($uriPath === '/roster/update-profile' && $method === 'POST') {
        $send($rosterCtrl->handleUpdateProfile($session, $_POST));
    } elseif ($uriPath === '/roster/totp-policy' && $method === 'POST') {
        $send($rosterCtrl->handleTotpPolicy($session, $_POST, $ip));
    } elseif ($uriPath === '/tracker/print' && $method === 'GET') {
        echo $v4Ctrl->renderPrintTracker($session, $_GET);
    } elseif ($uriPath === '/instrument/print' && $method === 'GET') {
        echo $v4Ctrl->renderPrintInstrument($session, (string) ($_GET['program'] ?? 'BSCS'), $_GET);
    } elseif ($uriPath === '/binder-kit/print' && $method === 'GET') {
        echo $v4Ctrl->renderBinderToolkit($session, $_GET);
    } else {
        http_response_code(404);
        echo LayoutView::render('Not Found', '<div class="card"><h1>404 Not Found</h1></div>', $session);
    }
} catch (RuntimeException $e) {
    $code = in_array((int) $e->getCode(), [400, 401, 403, 404, 409, 422, 423, 429], true) ? (int) $e->getCode() : 400;
    if ($code === 403 && isset($pdo, $session) && is_array($session) && !empty($session['officer_id'])) {
        $pdo->prepare(
            'INSERT INTO security_audit_logs (actor_officer_id, event_type, detail_json, ip_address)
             VALUES (?, \'AUTHZ_DENIED_403\', ?, ?)'
        )->execute([
            (int) $session['officer_id'],
            json_encode(['path' => $uriPath, 'reason' => $e->getMessage()], JSON_UNESCAPED_SLASHES),
            $ip ?? '127.0.0.1',
        ]);
    }
    http_response_code($code);
    if ($isApi) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => ['code' => 'HTTP_' . $code, 'message' => $e->getMessage()]]);
    } else {
        echo LayoutView::render('Request Blocked', '<div class="card"><div class="alert alert-err">' . LayoutView::e($e->getMessage()) . '</div></div>');
    }
} catch (Throwable) {
    http_response_code(500);
    if ($isApi) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => ['code' => 'INTERNAL_ERROR', 'message' => 'An unexpected error occurred.']]);
    } else {
        echo LayoutView::render('Server Error', '<div class="card"><div class="alert alert-err">An unexpected error occurred.</div></div>');
    }
}
