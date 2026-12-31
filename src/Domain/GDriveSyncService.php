<?php
declare(strict_types=1);

namespace App\Domain;

use App\Config\Env;
use PDO;
use RuntimeException;

final class GDriveSyncService
{
    public const MULTIPART_THRESHOLD_BYTES = 5_242_880; // 5 MB

    /** @var callable */
    private $httpTransport;

    /**
     * @param callable|null $httpTransport fn(string $method, string $url, array $headers, string $body): array{status: int, headers: array<string,string>, body: string}
     */
    public function __construct(
        private readonly PDO $pdo,
        ?callable $httpTransport = null
    ) {
        $this->httpTransport = $httpTransport ?? [self::class, 'curlTransport'];
    }

    /**
     * @return array{configured: bool, last_sync_status: string, last_sync_finished_at: string|null, synced_files_count: int, conflicts_count: int, last_error_message: string}
     */
    public function getHealthStatus(): array
    {
        $row = $this->pdo->query('SELECT * FROM v3_gdrive_sync_state WHERE id = 1')->fetch();
        $saPath = Env::get('GDRIVE_SERVICE_ACCOUNT_JSON', '');
        $rootId = Env::get('GDRIVE_ROOT_FOLDER_ID', '');
        $configured = $saPath !== '' && $rootId !== '' && is_file($saPath);

        return [
            'configured' => $configured,
            'last_sync_status' => (string) ($row['last_sync_status'] ?? 'NEVER_RUN'),
            'last_sync_finished_at' => $row['last_sync_finished_at'] ?? null,
            'synced_files_count' => (int) ($row['synced_files_count'] ?? 0),
            'conflicts_count' => (int) ($row['conflicts_count'] ?? 0),
            'last_error_message' => (string) ($row['last_error_message'] ?? ''),
        ];
    }

    public function getAccessToken(string $serviceAccountJsonPath): string
    {
        $state = $this->pdo->query('SELECT cached_access_token, token_expires_at FROM v3_gdrive_sync_state WHERE id = 1')->fetch();
        if (!empty($state['cached_access_token']) && !empty($state['token_expires_at'])) {
            $expTs = strtotime((string) $state['token_expires_at'] . ' UTC');
            if ($expTs !== false && $expTs > time() + 60) {
                return (string) $state['cached_access_token'];
            }
        }

        $raw = file_get_contents($serviceAccountJsonPath);
        if ($raw === false) {
            throw new RuntimeException('Cannot read Service Account JSON at ' . $serviceAccountJsonPath);
        }
        $sa = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $now = time();
        $jwt = self::buildRs256Jwt(
            (string) $sa['client_email'],
            (string) $sa['private_key'],
            'https://www.googleapis.com/auth/drive',
            (string) ($sa['token_uri'] ?? 'https://oauth2.googleapis.com/token'),
            $now
        );

        $resp = ($this->httpTransport)(
            'POST',
            (string) ($sa['token_uri'] ?? 'https://oauth2.googleapis.com/token'),
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ])
        );
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            throw new RuntimeException('Google OAuth token exchange failed (HTTP ' . $resp['status'] . ')');
        }
        $tok = json_decode($resp['body'], true, 512, JSON_THROW_ON_ERROR);
        $accessToken = (string) ($tok['access_token'] ?? '');
        $expiresIn = (int) ($tok['expires_in'] ?? 3600);
        if ($accessToken === '') {
            throw new RuntimeException('Google OAuth response missing access_token');
        }

        $expDate = gmdate('Y-m-d H:i:s', $now + $expiresIn);
        $this->pdo->prepare('UPDATE v3_gdrive_sync_state SET cached_access_token = ?, token_expires_at = ? WHERE id = 1')
            ->execute([$accessToken, $expDate]);

        return $accessToken;
    }

    public static function buildRs256Jwt(string $clientEmail, string $privateKeyPem, string $scope, string $aud, int $now): string
    {
        $b64Url = static fn (string $d): string => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
        $header = $b64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claim = $b64Url((string) json_encode([
            'iss' => $clientEmail,
            'scope' => $scope,
            'aud' => $aud,
            'exp' => $now + 3600,
            'iat' => $now,
        ]));
        $unsigned = $header . '.' . $claim;
        $sig = '';
        if (!openssl_sign($unsigned, $sig, $privateKeyPem, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('OpenSSL RS256 signing failed for Service Account JWT.');
        }
        return $unsigned . '.' . $b64Url($sig);
    }

    /**
     * @return array{ok: bool, synced: int, conflicts: int, message: string}
     */
    public function syncIncremental(?string $saJsonOverride = null, ?string $rootFolderOverride = null): array
    {
        $saPath = $saJsonOverride ?? Env::get('GDRIVE_SERVICE_ACCOUNT_JSON', '');
        $rootId = $rootFolderOverride ?? Env::get('GDRIVE_ROOT_FOLDER_ID', '');
        if ($saPath === '' || $rootId === '' || !is_file($saPath)) {
            return ['ok' => false, 'synced' => 0, 'conflicts' => 0, 'message' => 'Google Drive credentials not configured in .env.'];
        }

        // Atomic sync lock check
        $lockStmt = $this->pdo->prepare(
            "UPDATE v3_gdrive_sync_state SET sync_lock_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), last_sync_started_at = UTC_TIMESTAMP()
             WHERE id = 1 AND (sync_lock_until IS NULL OR sync_lock_until < UTC_TIMESTAMP())"
        );
        $lockStmt->execute();
        if ($lockStmt->rowCount() === 0) {
            return ['ok' => false, 'synced' => 0, 'conflicts' => 0, 'message' => 'Another Drive sync is already in progress.'];
        }

        $synced = 0;
        $conflicts = 0;
        try {
            $token = $this->getAccessToken($saPath);
            $state = $this->pdo->query('SELECT start_page_token FROM v3_gdrive_sync_state WHERE id = 1')->fetch();
            $pageToken = (string) ($state['start_page_token'] ?? '');

            if ($pageToken === '') {
                $tpResp = ($this->httpTransport)(
                    'GET',
                    'https://www.googleapis.com/drive/v3/changes/startPageToken',
                    ['Authorization: Bearer ' . $token],
                    ''
                );
                $tpJson = json_decode($tpResp['body'], true, 512, JSON_THROW_ON_ERROR);
                $pageToken = (string) ($tpJson['startPageToken'] ?? '1');

                $listResp = ($this->httpTransport)(
                    'GET',
                    'https://www.googleapis.com/drive/v3/files?pageSize=200&fields=' . rawurlencode('files(id,name,mimeType,size,md5Checksum,modifiedTime,webViewLink,trashed,shared,parents)'),
                    ['Authorization: Bearer ' . $token],
                    ''
                );
                $items = json_decode($listResp['body'], true, 512, JSON_THROW_ON_ERROR)['files'] ?? [];
            } else {
                $chgResp = ($this->httpTransport)(
                    'GET',
                    'https://www.googleapis.com/drive/v3/changes?pageToken=' . rawurlencode($pageToken) . '&fields=' . rawurlencode('newStartPageToken,changes(fileId,removed,file(id,name,mimeType,size,md5Checksum,modifiedTime,webViewLink,trashed,shared,parents))'),
                    ['Authorization: Bearer ' . $token],
                    ''
                );
                $chgJson = json_decode($chgResp['body'], true, 512, JSON_THROW_ON_ERROR);
                $pageToken = (string) ($chgJson['newStartPageToken'] ?? $pageToken);
                $items = [];
                foreach ($chgJson['changes'] ?? [] as $chg) {
                    if (!empty($chg['file'])) {
                        $items[] = $chg['file'];
                    }
                }
            }

            foreach ($items as $file) {
                $res = $this->reconcileDriveFile($token, $file);
                $synced++;
                if ($res === 'SYNC_CONFLICT') {
                    $conflicts++;
                }
            }

            $this->pdo->prepare(
                "UPDATE v3_gdrive_sync_state
                 SET start_page_token = ?, sync_lock_until = NULL, last_sync_finished_at = UTC_TIMESTAMP(),
                     last_sync_status = 'OK', last_error_message = '', synced_files_count = ?, conflicts_count = ?
                 WHERE id = 1"
            )->execute([$pageToken, $synced, $conflicts]);

            return ['ok' => true, 'synced' => $synced, 'conflicts' => $conflicts, 'message' => 'Drive sync completed.'];
        } catch (\Throwable $e) {
            $this->pdo->prepare(
                "UPDATE v3_gdrive_sync_state
                 SET sync_lock_until = NULL, last_sync_finished_at = UTC_TIMESTAMP(),
                     last_sync_status = 'ERROR', last_error_message = ?
                 WHERE id = 1"
            )->execute([substr($e->getMessage(), 0, 490)]);
            return ['ok' => false, 'synced' => $synced, 'conflicts' => $conflicts, 'message' => $e->getMessage()];
        }
    }

    /**
     * Upload file using multipart (<= 5 MB) or resumable (> 5 MB).
     *
     * @return array{id: string, webViewLink: string, md5Checksum: string, upload_mode: string}
     */
    public function uploadFile(string $token, string $parentFolderId, string $fileName, string $bytes, string $mimeType): array
    {
        $safeName = MirrorHygieneService::sanitizeFilename($fileName);
        if (strlen($bytes) <= self::MULTIPART_THRESHOLD_BYTES) {
            $boundary = 'rqat_' . bin2hex(random_bytes(8));
            $meta = json_encode(['name' => $safeName, 'parents' => [$parentFolderId]]);
            $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n$meta\r\n"
                . "--$boundary\r\nContent-Type: $mimeType\r\n\r\n$bytes\r\n--$boundary--";
            $resp = ($this->httpTransport)(
                'POST',
                'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,webViewLink,md5Checksum',
                ['Authorization: Bearer ' . $token, 'Content-Type: multipart/related; boundary=' . $boundary],
                $body
            );
            $data = json_decode($resp['body'], true, 512, JSON_THROW_ON_ERROR);
            return [
                'id' => (string) ($data['id'] ?? ''),
                'webViewLink' => (string) ($data['webViewLink'] ?? ''),
                'md5Checksum' => (string) ($data['md5Checksum'] ?? md5($bytes)),
                'upload_mode' => 'multipart',
            ];
        }

        // Resumable upload (> 5 MB)
        $initResp = ($this->httpTransport)(
            'POST',
            'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id,webViewLink,md5Checksum',
            [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json; charset=UTF-8',
                'X-Upload-Content-Type: ' . $mimeType,
                'X-Upload-Content-Length: ' . strlen($bytes),
            ],
            (string) json_encode(['name' => $safeName, 'parents' => [$parentFolderId]])
        );
        $uploadUrl = $initResp['headers']['location'] ?? $initResp['headers']['Location'] ?? '';
        if ($uploadUrl === '') {
            throw new RuntimeException('Resumable upload initiation failed to return Location header.');
        }
        $putResp = ($this->httpTransport)(
            'PUT',
            $uploadUrl,
            ['Content-Type: ' . $mimeType, 'Content-Length: ' . strlen($bytes)],
            $bytes
        );
        $data = json_decode($putResp['body'], true, 512, JSON_THROW_ON_ERROR);
        return [
            'id' => (string) ($data['id'] ?? ''),
            'webViewLink' => (string) ($data['webViewLink'] ?? ''),
            'md5Checksum' => (string) ($data['md5Checksum'] ?? md5($bytes)),
            'upload_mode' => 'resumable',
        ];
    }

    /**
     * @param array<string, mixed> $file
     */
    private function reconcileDriveFile(string $token, array $file): string
    {
        $driveId = (string) ($file['id'] ?? '');
        $name = MirrorHygieneService::sanitizeFilename((string) ($file['name'] ?? 'unnamed'));
        $mime = (string) ($file['mimeType'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        $md5 = (string) ($file['md5Checksum'] ?? '');
        $webUrl = (string) ($file['webViewLink'] ?? '');
        $trashed = !empty($file['trashed']);
        $shared = !empty($file['shared']);
        $modTime = isset($file['modifiedTime']) ? gmdate('Y-m-d H:i:s', strtotime((string) $file['modifiedTime']) ?: time()) : gmdate('Y-m-d H:i:s');

        if ($trashed) {
            $this->pdo->prepare("UPDATE v3_deliverables SET sync_status = 'MISSING_IN_DRIVE' WHERE for_review_drive_id = ? OR finalized_drive_id = ?")
                ->execute([$driveId, $driveId]);
            return 'MISSING_IN_DRIVE';
        }

        // Check conflict if deliverable has differing local update & drive md5
        $existingMirror = $this->pdo->prepare('SELECT mirror_file_id, drive_md5, last_synced_at FROM v3_mirror_files WHERE drive_file_id = ? LIMIT 1');
        $existingMirror->execute([$driveId]);
        $mRow = $existingMirror->fetch();

        $delivStmt = $this->pdo->prepare('SELECT deliverable_id, portal_updated_at, sync_status FROM v3_deliverables WHERE for_review_drive_id = ? OR finalized_drive_id = ? LIMIT 1');
        $delivStmt->execute([$driveId, $driveId]);
        $dRow = $delivStmt->fetch();

        if ($dRow && $mRow && !empty($mRow['last_synced_at']) && $md5 !== '' && $md5 !== (string) $mRow['drive_md5']) {
            if (strtotime((string) $dRow['portal_updated_at']) > strtotime((string) $mRow['last_synced_at'])) {
                $this->pdo->prepare("UPDATE v3_deliverables SET sync_status = 'SYNC_CONFLICT' WHERE deliverable_id = ?")
                    ->execute([(int) $dRow['deliverable_id']]);
                return 'SYNC_CONFLICT';
            }
        }

        // Fetch bytes for hygiene check (use export for native Google Docs)
        $bytes = '';
        if (str_starts_with($mime, 'application/vnd.google-apps.document')) {
            $dl = ($this->httpTransport)(
                'GET',
                'https://www.googleapis.com/drive/v3/files/' . rawurlencode($driveId) . '/export?mimeType=' . rawurlencode('application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
                ['Authorization: Bearer ' . $token],
                ''
            );
            $bytes = $dl['body'];
            $name .= '.docx';
        } elseif (!str_starts_with($mime, 'application/vnd.google-apps.folder')) {
            $dl = ($this->httpTransport)(
                'GET',
                'https://www.googleapis.com/drive/v3/files/' . rawurlencode($driveId) . '?alt=media',
                ['Authorization: Bearer ' . $token],
                ''
            );
            $bytes = $dl['body'];
        }

        $hyg = MirrorHygieneService::inspectBytes($name, $bytes, 'FOR_REVIEW', $mime);
        $rel = 'gdrive/' . $driveId . '/' . $name;
        $this->pdo->prepare(
            "INSERT INTO v3_mirror_files (relative_path, path_hash, top_folder, file_name, ext, size_bytes, folder_layer, hygiene_status, hygiene_reason, drive_file_id, drive_web_url, drive_md5, drive_modified_at, viewer_shared, last_synced_at)
             VALUES (?, ?, 'GoogleDrive', ?, ?, ?, 'FOR_REVIEW', ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                size_bytes = VALUES(size_bytes),
                hygiene_status = VALUES(hygiene_status),
                hygiene_reason = VALUES(hygiene_reason),
                drive_web_url = VALUES(drive_web_url),
                drive_md5 = VALUES(drive_md5),
                drive_modified_at = VALUES(drive_modified_at),
                viewer_shared = VALUES(viewer_shared),
                last_synced_at = UTC_TIMESTAMP()"
        )->execute([
            $rel,
            hash('sha256', $rel),
            $name,
            strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            $size,
            $hyg['status'],
            $hyg['reason'],
            $driveId,
            $webUrl,
            $md5,
            $modTime,
            $shared ? 1 : 0,
        ]);

        return 'SYNCED';
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, headers: array<string,string>, body: string}
     */
    public static function curlTransport(string $method, string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL');
        }
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$respHeaders): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $respBody = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err !== '' && $status === 0) {
            throw new RuntimeException('Google Drive HTTP transport error: ' . $err);
        }
        return ['status' => $status, 'headers' => $respHeaders, 'body' => $respBody];
    }
}
