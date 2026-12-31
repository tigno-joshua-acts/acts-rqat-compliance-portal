$ErrorActionPreference = 'Stop'

$portalRoot = Split-Path -Parent $PSScriptRoot
$phpBin = 'D:\xampp\php\php.exe'
$pythonBin = 'python'
$auditorDir = 'c:\2026RQAT\.agents\skills\rqat-artifact-and-audit-engine\scripts'

if (-not (Test-Path $phpBin)) {
    Write-Error "PHP binary not found at $phpBin"
    exit 1
}

$allFiles = Get-ChildItem -Path $portalRoot -Recurse -File | Where-Object {
    $rel = $_.FullName.Substring($portalRoot.Length + 1).Replace('\', '/')
    $isIgnored = (
        $rel -like '.git/*' -or
        $rel -like '.stitch/*' -or
        $rel -like 'var/*' -or
        $rel -eq '.env' -or
        $rel -eq '.env.local' -or
        $rel -eq '.env.dev' -or
        $rel -eq '.env.test'
    )
    -not $isIgnored
}

$phpFiles = $allFiles | Where-Object { $_.Extension -eq '.php' }
$errors = New-Object System.Collections.Generic.List[string]

$suppressionPattern = '(?m)(?:^|[=\s(;,!])@(?:mysqli_|PDO|openssl_|unlink|file_|fopen|fread|fwrite|mkdir|rmdir|session_|json_|header|\$[A-Za-z_])'
$checkerSilencePattern = 'phpstan-ignore|psalm-suppress|nosemgrep|gitleaks:allow|eslint-disable'
$mailPattern = '\bmail\s*\(|PHPMailer|Swift_Mailer|Symfony\\Component\\Mailer'
$stubPattern = 'throw\s+new\s+\\?(?:Runtime)?Exception\s*\(\s*[''"]Not implemented|//\s*TODO\b|/\*\s*TODO\b|catch\s*\([^)]+\)\s*\{\s*\}'

foreach ($file in $phpFiles) {
    $lintOut = & $phpBin -l $file.FullName 2>&1
    if ($LASTEXITCODE -ne 0) {
        $errors.Add("PHP syntax error in $($file.FullName): $lintOut")
        continue
    }

    $content = Get-Content -Path $file.FullName -Raw -Encoding UTF8
    $headLines = ($content -split "`r?`n" | Select-Object -First 6) -join "`n"
    if ($headLines -notmatch 'declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;') {
        $errors.Add("Missing declare(strict_types=1); in $($file.FullName)")
    }
    if ($content -match $suppressionPattern) {
        $errors.Add("Forbidden @ error suppression in $($file.FullName)")
    }
    if ($content -match $checkerSilencePattern) {
        $errors.Add("Forbidden checker suppression comment in $($file.FullName)")
    }
    if ($content -match $mailPattern) {
        $errors.Add("Forbidden outbound mail/SMTP reference in $($file.FullName)")
    }
    if ($content -match $stubPattern) {
        $errors.Add("Forbidden unimplemented stub or empty catch in $($file.FullName)")
    }
}

$pyScript = @"
import json, sys
from pathlib import Path
sys.path.insert(0, r'$auditorDir')
from auditor import audit_file

portal_root = Path(r'$portalRoot')
excluded_names = {'.env', '.env.local', '.env.dev', '.env.test'}
excluded_dirs = {'.git', '.stitch', 'var', '__pycache__'}
findings_all = []
checked = 0
for p in sorted(portal_root.rglob('*')):
    if not p.is_file():
        continue
    rel_parts = p.relative_to(portal_root).parts
    if any(part in excluded_dirs for part in rel_parts):
        continue
    if p.name in excluded_names:
        continue
    checked += 1
    for f in audit_file(p):
        findings_all.append({
            'path': str(p),
            'code': f.code,
            'severity': f.severity,
            'message': f.message,
        })
print(json.dumps({'checked_files': checked, 'finding_count': len(findings_all), 'findings': findings_all}))
sys.exit(1 if findings_all else 0)
"@

$auditOut = $pyScript | & $pythonBin - 2>&1
if ($LASTEXITCODE -ne 0) {
    $errors.Add("Hygiene audit failed: $auditOut")
}

if ($errors.Count -gt 0) {
    foreach ($err in $errors) {
        Write-Error $err
    }
    exit 1
}

Write-Output "check-fast PASS: $($phpFiles.Count) PHP files linted; hygiene audit -> $auditOut"
exit 0
