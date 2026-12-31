<?php
declare(strict_types=1);

namespace App\Domain;

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config\Database;
use App\Config\Env;
use PDO;
use RuntimeException;

if (!class_exists(Seeder::class, false)) {
    final class Seeder
    {
        /**
         * @return array{institutes: int, officers: int, pic_mappings: int, bootstrap_token: string|null, bootstrap_login_id: string}
         */
        public static function seed(
            PDO $pdo,
            string $actsProfilePath,
            string $psgCatalogPath,
            string $bootstrapLoginId
        ): array {
            $rawProfile = file_get_contents($actsProfilePath);
            $rawPsg = file_get_contents($psgCatalogPath);
            if ($rawProfile === false || $rawPsg === false) {
                throw new RuntimeException('Unable to read CHED baseline JSON files.');
            }
            $profile = json_decode($rawProfile, true, 512, JSON_THROW_ON_ERROR);

            $instStmt = $pdo->prepare(
                'INSERT INTO institutes (code, name) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE name = VALUES(name)'
            );
            $instituteNames = [
                'IICT' => 'Institute of Information and Computing Technologies',
                'IMPS' => 'Institute of Management and Professional Studies',
            ];
            foreach ($instituteNames as $code => $name) {
                $instStmt->execute([$code, $name]);
            }

            $instMap = [];
            foreach ($pdo->query('SELECT institute_id, code FROM institutes')->fetchAll() as $row) {
                $instMap[(string) $row['code']] = (int) $row['institute_id'];
            }

            $instProfStmt = $pdo->prepare(
                'INSERT INTO institution_profile (institution_code, institution_name, short_name)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE institution_name = VALUES(institution_name), short_name = VALUES(short_name)'
            );
            $instProfStmt->execute([
                (string) $profile['institution_code'],
                (string) $profile['institution_name'],
                (string) $profile['short_name'],
            ]);
            $institutionId = (int) $pdo->query(
                "SELECT institution_id FROM institution_profile WHERE institution_code = " . $pdo->quote((string) $profile['institution_code'])
            )->fetchColumn();

            $permitStmt = $pdo->prepare(
                'INSERT IGNORE INTO statutory_permits (institution_id, permit_type, status) VALUES (?, ?, ?)'
            );
            foreach (['SEC', 'TCT_OR_LEASE', 'LGU_EDUC_OCCUPANCY', 'FSIC', 'SANITARY'] as $pType) {
                $permitStmt->execute([$institutionId, $pType, 'STATUTORY_BLOCKER']);
            }

            $officersSpec = [
                ['MALIGAYA, DENNIS', 'VPAA / IQAA Chairperson', null, ['VPAA_SUPERVISED'], [['CHAIRPERSON', null]]],
                ['ASPECTO, ABEGALE', 'VP for Student Affairs & Services', null, ['INDEPENDENT_COUNTER_SIGNER'], [['LINE_VP', null]]],
                ['GAGTAN, JOVENCIO', 'President / BOT Chair', null, [], [['PRESIDENT_BOT', null]]],
                ['GAGTAN, MARK JOSEPH', 'Senior Vice President', null, [], [['LINE_VP', null]]],
                ['ASPECTO, RANDOLPH', 'VP for Admin & HR', null, [], [['LINE_VP', null]]],
                ['GAGTAN, ESTELITA', 'VP for Finance', null, [], [['LINE_VP', null], ['PIC', null]]],
                ['YAMSON, ROCLYN', 'IICT Dean / Co-Chair & MIS Head', 'IICT', ['IICT_COCHAIR', 'MIS_HEAD'], [['CO_CHAIR_DEAN', 'IICT'], ['PIC', 'IICT']]],
                ['VALERA, IGNA ANA', 'IMPS Dean / Co-Chair & BSNEd Chair', 'IMPS', ['IMPS_COCHAIR'], [['CO_CHAIR_DEAN', 'IMPS'], ['PIC', 'IMPS']]],
                ['TIGNO, JOSHUA', 'IICT Secretariat & BSEMC Chair', 'IICT', ['IICT_SECR'], [['SECRETARIAT', 'IICT'], ['PIC', 'IICT'], ['MIS_ADMIN', null]]],
                ['BUENAVENTURA, CAREN MAE', 'IMPS Secretariat & BSTM Chair', 'IMPS', ['IMPS_SECR'], [['SECRETARIAT', 'IMPS'], ['PIC', 'IMPS']]],
                ['CARANDANG, PEARL', 'BSCS Program Chair', 'IICT', [], [['PIC', 'IICT']]],
                ['SUAREZ, ANGELO', 'BSIS Program Chair', 'IICT', [], [['PIC', 'IICT']]],
                ['VALENZUELA, JAYVIE', 'HR Head', null, [], [['PIC', null]]],
                ['CAINDOY, VANESSA', 'Registrar & NSTP Coordinator', null, ['REGISTRAR', 'NSTP'], [['PIC', null]]],
                ['LUSTRE, LETTY JOY', 'Head Librarian', null, [], [['PIC', null]]],
                ['BASILLIA, MARITES', 'Guidance Counselor', null, [], [['PIC', null]]],
                ['DAVID, EFREN', 'Physical Facilities & General Services Head', null, [], [['PIC', null]]],
                ['AMERGO, ROVIELYN', 'OSAS Coordinator & BSOA Chair', 'IMPS', ['OSAS', 'BSOA'], [['PIC', 'IMPS']]],
                ['VIERNES, GRACE', 'BPA Program Chair', 'IMPS', [], [['PIC', 'IMPS']]],
            ];

            $offStmt = $pdo->prepare(
                'INSERT INTO officers (full_name, institutional_title, institute_id, dual_hat_conflict_keys, is_active)
                 VALUES (?, ?, ?, ?, 1)
                 ON DUPLICATE KEY UPDATE institutional_title = VALUES(institutional_title), institute_id = VALUES(institute_id), dual_hat_conflict_keys = VALUES(dual_hat_conflict_keys)'
            );
            $chkRoleStmt = $pdo->prepare(
                'SELECT 1 FROM officer_roles WHERE officer_id = ? AND role_code = ? AND institute_scope <=> ? LIMIT 1'
            );
            $roleStmt = $pdo->prepare(
                'INSERT IGNORE INTO officer_roles (officer_id, role_code, institute_scope) VALUES (?, ?, ?)'
            );

            $officerIds = [];
            foreach ($officersSpec as [$fullName, $title, $instCode, $conflicts, $roles]) {
                $instId = $instCode !== null ? ($instMap[$instCode] ?? null) : null;
                $offStmt->execute([$fullName, $title, $instId, json_encode($conflicts, JSON_THROW_ON_ERROR)]);
                $oidStmt = $pdo->prepare('SELECT officer_id FROM officers WHERE full_name = ?');
                $oidStmt->execute([$fullName]);
                $oid = (int) $oidStmt->fetchColumn();
                $officerIds[$fullName] = $oid;
                foreach ($roles as [$rCode, $rScope]) {
                    $chkRoleStmt->execute([$oid, $rCode, $rScope]);
                    if ($chkRoleStmt->fetchColumn() === false) {
                        $roleStmt->execute([$oid, $rCode, $rScope]);
                    }
                }
            }

            $picSpecs = [
                ['PIC-01', 'YAMSON, ROCLYN', 'ACTS-2026-LTR-001', ['Part I: LMS/ILS', 'Part II: Laboratory, Bandwidth & Digital Staging']],
                ['PIC-02', 'CARANDANG, PEARL', 'ACTS-2026-LTR-002', ['Part II: BSCS Curriculum, OBTLPs, OBE/ISA & CQI']],
                ['PIC-03', 'SUAREZ, ANGELO', 'ACTS-2026-LTR-003', ['Part II: BSIS Curriculum, OBTLPs, OBE/ISA & CQI']],
                ['PIC-04', 'TIGNO, JOSHUA', 'ACTS-2026-LTR-004', ['Part II: BSEMC Curriculum, OBTLPs, OBE/ISA & IICT Secretariat QC']],
                ['PIC-05', 'VALENZUELA, JAYVIE', 'ACTS-2026-LTR-005', ['Part II: Administration, Faculty 201 Files, Contracts & Load']],
                ['PIC-06', 'CAINDOY, VANESSA', 'ACTS-2026-LTR-006', ['Part I: NSTP Modules & MOAs', 'Part II: Curriculum Prospectuses & Schedules']],
                ['PIC-07', 'LUSTRE, LETTY JOY', 'ACTS-2026-LTR-007', ['Part I: CMO 22 s. 2021 Library Titles, Policies & Staffing']],
                ['PIC-08', 'BASILLIA, MARITES', 'ACTS-2026-LTR-008', ['Part I: CMO 09 s. 2013 Guidance, RGC, Mental Health & Psychometric']],
                ['PIC-09', 'DAVID, EFREN', 'ACTS-2026-LTR-009', ['Part I: Occupancy, FSIC, BP 344, Clinic & Security Facilities']],
                ['PIC-10', 'AMERGO, ROVIELYN', 'ACTS-2026-LTR-010', ['Part I: SAS/CODI', 'Part II: BSOA Curriculum & OJT']],
                ['PIC-11', 'MALIGAYA, DENNIS', 'ACTS-2026-LTR-011', ['Part I: Feasibility', 'Part II: OBE/ISA, FDP, Research & IPR']],
                ['PIC-12', 'GAGTAN, ESTELITA', 'ACTS-2026-LTR-012', ['Part I: TOSF, School Bond, Application/Inspection Fees & Budget']],
            ];

            $picStmt = $pdo->prepare(
                'INSERT INTO pic_deliverable_mappings (pic_code, officer_id, letter_ref, assigned_areas_json)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE officer_id = VALUES(officer_id), letter_ref = VALUES(letter_ref), assigned_areas_json = VALUES(assigned_areas_json)'
            );
            foreach ($picSpecs as [$pCode, $name, $ltr, $areas]) {
                $picStmt->execute([$pCode, $officerIds[$name], $ltr, json_encode($areas, JSON_THROW_ON_ERROR)]);
            }

            if ($pdo->query("SHOW TABLES LIKE 'psg_catalog'")->fetchColumn() !== false) {
                (new PsgCatalogService($pdo))->seedFromJson($psgCatalogPath);
            }
            if ($pdo->query("SHOW TABLES LIKE 'instrument_sections'")->fetchColumn() !== false) {
                (new InstrumentEngineService($pdo))->seedCanonicalSections(
                    dirname($psgCatalogPath) . DIRECTORY_SEPARATOR . 'ched_instrument_schema.json'
                );
            }

            $bootstrapToken = null;
            $adminId = $officerIds['TIGNO, JOSHUA'];
            $activeAdminCreds = (int) $pdo->query(
                "SELECT COUNT(*) FROM auth_credentials c INNER JOIN officer_roles r ON r.officer_id = c.officer_id WHERE r.role_code = 'MIS_ADMIN' AND c.is_enabled = 1"
            )->fetchColumn();

            if ($activeAdminCreds === 0) {
                $pdo->prepare("DELETE FROM auth_activation_tokens WHERE officer_id = ? AND purpose = 'ACTIVATE' AND consumed_at IS NULL")->execute([$adminId]);
                $bootstrapToken = bin2hex(random_bytes(24));
                $tokenHash = hash('sha256', $bootstrapToken);
                $expiresAt = gmdate('Y-m-d H:i:s', time() + 172800);
                $insTok = $pdo->prepare(
                    "INSERT INTO auth_activation_tokens (officer_id, login_id, purpose, token_hash_sha256, issued_by_officer_id, expires_at)
                     VALUES (?, ?, 'ACTIVATE', ?, NULL, ?)"
                );
                $insTok->execute([$adminId, strtolower(trim($bootstrapLoginId)), $tokenHash, $expiresAt]);
            }

            return [
                'institutes' => count($instituteNames),
                'officers' => count($officersSpec),
                'pic_mappings' => count($picSpecs),
                'bootstrap_token' => $bootstrapToken,
                'bootstrap_login_id' => strtolower(trim($bootstrapLoginId)),
            ];
        }
    }
}

$isCliExec = (PHP_SAPI === 'cli' || (PHP_SAPI === 'cgi-fcgi' && empty($_SERVER['REQUEST_METHOD'])))
    && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__);

if ($isCliExec) {
    try {
        $env = 'dev';
        foreach ($argv ?? [] as $arg) {
            if (str_starts_with((string) $arg, '--env=')) {
                $env = substr((string) $arg, 6);
            }
        }
        Env::load($env);
        $pdo = Database::pdo($env);
        $profilePath = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'acts_profile.json';
        if (!is_file($profilePath)) {
            $profilePath = 'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\acts_profile.json';
        }
        $catalogPath = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'psg_catalog.json';
        if (!is_file($catalogPath)) {
            $catalogPath = 'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json';
        }
        $res = Seeder::seed(
            $pdo,
            $profilePath,
            $catalogPath,
            Env::get('BOOTSTRAP_ADMIN_LOGIN_ID', 'tigno.joshua.acts@gmail.com')
        );
        $existingRes = null;
        $existingFixture = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'existing_rqat_seed.json';
        if (is_file($existingFixture) && $pdo->query("SHOW TABLES LIKE 'rqat_evaluations'")->fetchColumn() !== false) {
            $existingRes = ExistingFindingsSeeder::seedFromJson($pdo, $existingFixture);
        }
        $v3Res = null;
        $v3Fixture = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'v3_deliverables_seed.json.gz';
        if (is_file($v3Fixture) && $pdo->query("SHOW TABLES LIKE 'v3_deliverables'")->fetchColumn() !== false) {
            $v3Res = \App\Domain\DeliverablesV3Seeder::seedFromJson($pdo, $v3Fixture);
        }
        echo json_encode([
            'env' => $env,
            'institutes' => $res['institutes'],
            'officers' => $res['officers'],
            'pic_mappings' => $res['pic_mappings'],
            'existing_findings' => $existingRes,
            'v3_deliverables' => $v3Res,
            'bootstrap_login_id' => $res['bootstrap_login_id'],
            'bootstrap_activate_url' => $res['bootstrap_token'] !== null ? '/activate?token=' . $res['bootstrap_token'] : null,
        ], JSON_PRETTY_PRINT) . "\n";
    } catch (\Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_PRETTY_PRINT) . "\n";
        exit(1);
    }
}
