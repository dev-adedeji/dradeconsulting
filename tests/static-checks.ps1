<#
  tests/static-checks.ps1
  Drade Consulting - static checks that need NO PHP and NO MySQL.

  Run:  powershell -ExecutionPolicy Bypass -File tests/static-checks.ps1
  Or:   pwsh -File tests/static-checks.ps1

  This script ONLY reads files and prints a PASS/FAIL summary per check.
  It never modifies the repository. It is a best-effort static analysis, not a
  substitute for running the app on a provisioned PHP+MySQL test environment.
#>

[CmdletBinding()]
param(
    [string]$RepoRoot = ''
)

$ErrorActionPreference = 'Stop'

# Resolve the repo root robustly (works when launched as -File or dot-sourced).
if ([string]::IsNullOrWhiteSpace($RepoRoot)) {
    $scriptDir = $PSScriptRoot
    if ([string]::IsNullOrWhiteSpace($scriptDir) -and $MyInvocation.MyCommand.Path) {
        $scriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
    }
    if ([string]::IsNullOrWhiteSpace($scriptDir)) {
        $scriptDir = (Get-Location).Path
    }
    $RepoRoot = Split-Path -Parent $scriptDir
}
$script:Results = New-Object System.Collections.Generic.List[object]

function Add-Result {
    param([string]$Id, [string]$Name, [bool]$Pass, [string]$Detail)
    $script:Results.Add([pscustomobject]@{ Id = $Id; Name = $Name; Pass = $Pass; Detail = $Detail })
    $tag = if ($Pass) { 'PASS' } else { 'FAIL' }
    $color = if ($Pass) { 'Green' } else { 'Red' }
    Write-Host ("[{0}] {1} - {2}" -f $tag, $Id, $Name) -ForegroundColor $color
    if ($Detail -and $Detail.Trim() -ne '') {
        Write-Host ("      " + $Detail) -ForegroundColor DarkGray
    }
}

function Read-BytesSafe {
    param([string]$Path)
    return [System.IO.File]::ReadAllBytes($Path)
}

function Get-Text {
    param([string]$Path)
    return [System.IO.File]::ReadAllText($Path)
}

Write-Host "Drade Consulting static checks" -ForegroundColor Cyan
Write-Host ("Repo root: " + $RepoRoot) -ForegroundColor Cyan
Write-Host ("PowerShell: " + $PSVersionTable.PSVersion.ToString()) -ForegroundColor Cyan
Write-Host ''

if (-not (Test-Path -LiteralPath $RepoRoot)) {
    Write-Host ("Repo root not found: " + $RepoRoot) -ForegroundColor Red
    exit 2
}

# Discover PHP files (exclude .git; include everything else).
$phpFiles = @(Get-ChildItem -LiteralPath $RepoRoot -Recurse -File -Filter '*.php' |
    Where-Object { $_.FullName -notmatch '\\\.git\\' })

Write-Host ("PHP files discovered: " + $phpFiles.Count) -ForegroundColor Cyan
Write-Host ''

# ---------------------------------------------------------------------------
# CHECK 1 - every require_once/require path resolves to an existing file
# ---------------------------------------------------------------------------
$reqRegex = [regex]"(?:require_once|require)\s*(?:\(\s*)?(?:__DIR__\s*\.\s*)?('([^']+)'|""([^""]+)"")"
$reqProblems = New-Object System.Collections.Generic.List[string]
$reqCount = 0

foreach ($f in $phpFiles) {
    $text = Get-Text -Path $f.FullName
    foreach ($m in $reqRegex.Matches($text)) {
        $raw = if ($m.Groups[2].Success) { $m.Groups[2].Value } else { $m.Groups[3].Value }
        if ([string]::IsNullOrWhiteSpace($raw)) { continue }
        $reqCount++
        # Resolve relative to the including file's directory (the __DIR__ pattern).
        $resolved = Join-Path (Split-Path -Parent $f.FullName) $raw
        $resolved = [System.IO.Path]::GetFullPath($resolved)
        if (-not (Test-Path -LiteralPath $resolved)) {
            $rel = $f.FullName.Substring($RepoRoot.Length).TrimStart('\')
            $reqProblems.Add(("{0} -> {1}" -f $rel, $raw))
        }
    }
}
if ($reqProblems.Count -eq 0) {
    Add-Result -Id 'REQ-1' -Name ("require/require_once paths resolve (" + $reqCount + " checked)") -Pass $true -Detail ''
} else {
    Add-Result -Id 'REQ-1' -Name 'require/require_once paths resolve' -Pass $false -Detail ($reqProblems -join '; ')
}

# ---------------------------------------------------------------------------
# CHECK 2 - no BOM, and each PHP file starts with <?php
# ---------------------------------------------------------------------------
$bomProblems = New-Object System.Collections.Generic.List[string]
foreach ($f in $phpFiles) {
    $bytes = Read-BytesSafe -Path $f.FullName
    $rel = $f.FullName.Substring($RepoRoot.Length).TrimStart('\')
    if ($bytes.Length -ge 3 -and $bytes[0] -eq 0xEF -and $bytes[1] -eq 0xBB -and $bytes[2] -eq 0xBF) {
        $bomProblems.Add($rel + ' (UTF-8 BOM)')
        continue
    }
    if ($bytes.Length -ge 2 -and $bytes[0] -eq 0xFF -and $bytes[1] -eq 0xFE) {
        $bomProblems.Add($rel + ' (UTF-16 LE BOM)')
        continue
    }
    # UTF-16 BE
    if ($bytes.Length -ge 2 -and $bytes[0] -eq 0xFE -and $bytes[1] -eq 0xFF) {
        $bomProblems.Add($rel + ' (UTF-16 BE BOM)')
    }
}
if ($bomProblems.Count -eq 0) {
    Add-Result -Id 'BOM-1' -Name 'no UTF BOM in any .php file' -Pass $true -Detail ''
} else {
    Add-Result -Id 'BOM-1' -Name 'no UTF BOM in any .php file' -Pass $false -Detail ($bomProblems -join '; ')
}

# A file that contains NO "<?php" at all is a pure-HTML include partial (e.g.
# admin/partials/footer.php). That is legitimate and must not be flagged as a
# missing opening tag; it is only a problem if PHP code appears without a tag.
$openProblems = New-Object System.Collections.Generic.List[string]
$htmlPartials = New-Object System.Collections.Generic.List[string]
foreach ($f in $phpFiles) {
    $text = Get-Text -Path $f.FullName
    $rel = $f.FullName.Substring($RepoRoot.Length).TrimStart('\')
    # Strip a leading BOM char if present, then check the first non-whitespace token.
    $trimmed = $text.TrimStart([char]0xFEFF, ' ', "`t", "`r", "`n")
    if ($trimmed.StartsWith('<?php')) { continue }
    if ($text.Contains('<?php')) {
        # Has PHP somewhere but does not start with the tag (e.g. leading HTML then PHP) -> review.
        $openProblems.Add($rel + ' (contains <?php but does not start with it)')
    } else {
        # No PHP at all: a pure-HTML include partial.
        $htmlPartials.Add($rel)
    }
}
if ($openProblems.Count -eq 0) {
    $detail = if ($htmlPartials.Count -gt 0) { 'pure-HTML partials (no PHP): ' + ($htmlPartials -join ', ') } else { '' }
    Add-Result -Id 'TAG-1' -Name 'every .php either starts with <?php or is a pure-HTML partial' -Pass $true -Detail $detail
} else {
    Add-Result -Id 'TAG-1' -Name 'every .php starts with <?php' -Pass $false -Detail ($openProblems -join '; ')
}

# ---------------------------------------------------------------------------
# CHECK 3 - brace / paren / bracket balance per PHP file
# ---------------------------------------------------------------------------
$balanceProblems = New-Object System.Collections.Generic.List[string]
foreach ($f in $phpFiles) {
    $text = Get-Text -Path $f.FullName
    $rel = $f.FullName.Substring($RepoRoot.Length).TrimStart('\')
    $pairs = @{ '}' = '{'; ')' = '('; ']' = '[' }
    $open = @{ '{' = 0; '(' = 0; '[' = 0 }
    $inSingle = $false; $inDouble = $false; $inLine = $false; $inBlock = $false; $esc = $false
    $len = $text.Length
    for ($i = 0; $i -lt $len; $i++) {
        $c = $text[$i]
        $n = if ($i + 1 -lt $len) { $text[$i + 1] } else { [char]0 }
        if ($inLine) { if ($c -eq "`n") { $inLine = $false }; continue }
        if ($inBlock) { if ($c -eq '*' -and $n -eq '/') { $inBlock = $false; $i++ }; continue }
        if ($inSingle) {
            if ($esc) { $esc = $false; continue }
            if ($c -eq '\') { $esc = $true; continue }
            if ($c -eq "'") { $inSingle = $false }
            continue
        }
        if ($inDouble) {
            if ($esc) { $esc = $false; continue }
            if ($c -eq '\') { $esc = $true; continue }
            if ($c -eq '"') { $inDouble = $false }
            continue
        }
        if ($c -eq '/' -and $n -eq '/') { $inLine = $true; $i++; continue }
        if ($c -eq '#') { $inLine = $true; continue }
        if ($c -eq '/' -and $n -eq '*') { $inBlock = $true; $i++; continue }
        if ($c -eq "'") { $inSingle = $true; continue }
        if ($c -eq '"') { $inDouble = $true; continue }
        switch ($c) {
            '{' { $open['{']++ }
            '(' { $open['(']++ }
            '[' { $open['[']++ }
            '}' { $open['{']-- }
            ')' { $open['(']-- }
            ']' { $open['[']-- }
        }
    }
    $imbalance = @()
    foreach ($k in @('{', '(', '[')) { if ($open[$k] -ne 0) { $imbalance += ($k + ':' + $open[$k]) } }
    if ($imbalance.Count -gt 0) {
        $balanceProblems.Add(($rel + ' [' + ($imbalance -join ' ') + ']'))
    }
}
if ($balanceProblems.Count -eq 0) {
    Add-Result -Id 'BAL-1' -Name 'brace/paren/bracket balance per .php' -Pass $true -Detail '(heuristic; strings/comments stripped)'
} else {
    Add-Result -Id 'BAL-1' -Name 'brace/paren/bracket balance per .php' -Pass $false -Detail ($balanceProblems -join '; ')
}

# ---------------------------------------------------------------------------
# CHECK 4 - forbidden patterns
# ---------------------------------------------------------------------------
$allFiles = @(Get-ChildItem -LiteralPath $RepoRoot -Recurse -File |
    Where-Object { $_.FullName -notmatch '\\\.git\\' -and $_.Extension -match '^\.(php|js|html|sql|htaccess|ini)$' -or $_.Name -like '.htaccess' -or $_.Name -like '.user.ini' })

function Search-Pattern {
    param([string]$Regex, [string]$Label, [string[]]$Files, [bool]$Want)
    $hits = New-Object System.Collections.Generic.List[string]
    foreach ($f in $Files) {
        try { $text = Get-Text -Path $f.FullName } catch { continue }
        $rel = $f.FullName.Substring($RepoRoot.Length).TrimStart('\')
        $lines = $text -split "`r?`n"
        for ($i = 0; $i -lt $lines.Length; $i++) {
            if ($lines[$i] -match $Regex) {
                $hits.Add(("{0}:{1}: {2}" -f $rel, ($i + 1), $lines[$i].Trim()))
            }
        }
    }
    return $hits
}

# 4a. mysqli_ usage (project standard is PDO)
$hits = Search-Pattern -Regex '\bmysqli_|\bnew\s+mysqli\b|mysqli\s*\(' -Label 'mysqli' -Files @($phpFiles)
if ($hits.Count -eq 0) {
    Add-Result -Id 'FORB-1' -Name 'no mysqli_* usage (PDO standard)' -Pass $true -Detail ''
} else {
    Add-Result -Id 'FORB-1' -Name 'no mysqli_* usage (PDO standard)' -Pass $false -Detail ($hits -join '; ')
}

# 4b. eval( / exec( / shell_exec / system( / passthru( / popen(
$hits = Search-Pattern -Regex '\beval\s*\(|\bexec\s*\(|\bshell_exec\s*\(|\bsystem\s*\(|\bpassthru\s*\(|\bpopen\s*\(|\bproc_open\s*\(' -Files @($phpFiles)
if ($hits.Count -eq 0) {
    Add-Result -Id 'FORB-2' -Name 'no eval/exec/shell_exec/system/passthru/popen' -Pass $true -Detail ''
} else {
    Add-Result -Id 'FORB-2' -Name 'no eval/exec/shell_exec/system/passthru/popen' -Pass $false -Detail ($hits -join '; ')
}

# 4c. hardcoded paystack secret keys
$hits = Search-Pattern -Regex 'sk_live_[A-Za-z0-9]+|sk_test_[A-Za-z0-9]+' -Files $allFiles
if ($hits.Count -eq 0) {
    Add-Result -Id 'FORB-3' -Name 'no hardcoded Paystack secret key (sk_live/sk_test)' -Pass $true -Detail ''
} else {
    Add-Result -Id 'FORB-3' -Name 'no hardcoded Paystack secret key (sk_live/sk_test)' -Pass $false -Detail ($hits -join '; ')
}

# 4d. string-concatenated SQL in query()/prepare() (heuristic: query( ... . )
$hits = Search-Pattern -Regex '(query|prepare)\s*\([^;]*\)\s*\.\s*' -Files @($phpFiles)
if ($hits.Count -eq 0) {
    Add-Result -Id 'FORB-4' -Name 'no obvious string-concatenated SQL in query()/prepare()' -Pass $true -Detail '(heuristic)'
} else {
    Add-Result -Id 'FORB-4' -Name 'no obvious string-concatenated SQL in query()/prepare()' -Pass $false -Detail ($hits -join '; ')
}

# 4e. password storage uses a hash function, not plaintext
# Find files that reference password_hash and files that reference a password column.
$hashUses = @($phpFiles | Where-Object { (Get-Text -Path $_.FullName) -match '\bpassword_hash\s*\(' })
$plainColumns = Search-Pattern -Regex 'password\s*\)?\s*(VARCHAR|TEXT)|INSERT INTO[^;]*\bpassword\b[^h]' -Files @($phpFiles)
$schemaUsesHash = $false
$schemaPath = Join-Path $RepoRoot 'database/schema.sql'
if (Test-Path -LiteralPath $schemaPath) {
    $schemaUsesHash = ((Get-Text -Path $schemaPath) -match 'password_hash')
}
if ($hashUses.Count -ge 1 -and $schemaUsesHash) {
    Add-Result -Id 'FORB-5' -Name 'passwords stored with password_hash(); schema uses password_hash column' -Pass $true -Detail (($hashUses | ForEach-Object { $_.Name }) -join ', ')
} else {
    Add-Result -Id 'FORB-5' -Name 'passwords stored with password_hash(); schema uses password_hash column' -Pass $false -Detail ("hash call sites: " + $hashUses.Count + "; schema password_hash: " + $schemaUsesHash)
}

# ---------------------------------------------------------------------------
# CHECK 5 - .gitignore / secret hygiene
# ---------------------------------------------------------------------------
$gitignorePath = Join-Path $RepoRoot '.gitignore'
if (Test-Path -LiteralPath $gitignorePath) {
    $gi = Get-Text -Path $gitignorePath
    # Verify it does NOT ignore source/critical config that should be committed,
    # and that a real secret file is not tracked.
    $badIgnores = @()
    foreach ($pat in @('*.php', '*.js', '*.html', 'inc/', 'api/', 'admin/')) {
        if ($gi -match [regex]::Escape($pat)) { $badIgnores += $pat }
    }
    if ($badIgnores.Count -eq 0) {
        Add-Result -Id 'GIT-1' -Name '.gitignore does not hide source (.php/.js/.html/inc/api/admin)' -Pass $true -Detail ''
    } else {
        Add-Result -Id 'GIT-1' -Name '.gitignore does not hide source' -Pass $false -Detail ($badIgnores -join ', ')
    }
} else {
    Add-Result -Id 'GIT-1' -Name '.gitignore present' -Pass $false -Detail 'no .gitignore found'
}

# 5b. Any tracked/real secret config present?
$secretCandidates = @(Get-ChildItem -LiteralPath $RepoRoot -Recurse -File -Force |
    Where-Object { $_.FullName -notmatch '\\\.git\\' -and (
        $_.Name -eq 'drade-config.php' -or
        $_.Name -eq '.env' -or
        $_.Name -like '.env.*') })
if ($secretCandidates.Count -eq 0) {
    Add-Result -Id 'GIT-2' -Name 'no real secret file (drade-config.php / .env) in repo' -Pass $true -Detail ''
} else {
    Add-Result -Id 'GIT-2' -Name 'no real secret file in repo' -Pass $false -Detail (($secretCandidates | ForEach-Object { $_.FullName.Substring($RepoRoot.Length).TrimStart('\') }) -join ', ')
}

# 5c. config.sample.php must contain only placeholders (no real-looking secrets)
$samplePath = Join-Path $RepoRoot 'inc/config.sample.php'
if (Test-Path -LiteralPath $samplePath) {
    $sample = Get-Text -Path $samplePath
    $hasRealSecret = ($sample -match 'sk_live_|sk_test_[A-Za-z0-9]{10,}') -or
                     ($sample -match "db_pass'\s*=>\s*'(?!CHANGE_ME)[^']{6,}'") -or
                     ($sample -match "smtp_pass'\s*=>\s*'(?!CHANGE_ME)[^']{6,}'")
    if (-not $hasRealSecret) {
        Add-Result -Id 'GIT-3' -Name 'inc/config.sample.php holds placeholders only' -Pass $true -Detail ''
    } else {
        Add-Result -Id 'GIT-3' -Name 'inc/config.sample.php holds placeholders only' -Pass $false -Detail 'possible real secret value found'
    }
} else {
    Add-Result -Id 'GIT-3' -Name 'inc/config.sample.php present' -Pass $false -Detail 'not found'
}

# 5d. general high-entropy secret sniff across config-ish files
$secretHits = Search-Pattern -Regex "sk_live_[A-Za-z0-9]{10,}|AKIA[0-9A-Z]{16}|-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----" -Files $allFiles
if ($secretHits.Count -eq 0) {
    Add-Result -Id 'GIT-4' -Name 'no live-secret signatures committed' -Pass $true -Detail ''
} else {
    Add-Result -Id 'GIT-4' -Name 'no live-secret signatures committed' -Pass $false -Detail ($secretHits -join '; ')
}

# ---------------------------------------------------------------------------
# CHECK 6 - robots.txt disallows /admin/, /api/, /inc/
# ---------------------------------------------------------------------------
$robotsPath = Join-Path $RepoRoot 'robots.txt'
if (Test-Path -LiteralPath $robotsPath) {
    $robots = Get-Text -Path $robotsPath
    $missing = @()
    foreach ($need in @('/admin/', '/api/', '/inc/')) {
        if ($robots -notmatch [regex]::Escape($need)) { $missing += $need }
    }
    if ($missing.Count -eq 0) {
        Add-Result -Id 'ROB-1' -Name 'robots.txt disallows /admin/ /api/ /inc/' -Pass $true -Detail ''
    } else {
        Add-Result -Id 'ROB-1' -Name 'robots.txt disallows /admin/ /api/ /inc/' -Pass $false -Detail ('missing: ' + ($missing -join ', '))
    }
} else {
    Add-Result -Id 'ROB-1' -Name 'robots.txt present' -Pass $false -Detail 'not found'
}

# ---------------------------------------------------------------------------
# CHECK 7 - inc/ has its own deny .htaccess (defence in depth)
# ---------------------------------------------------------------------------
$incHt = Join-Path $RepoRoot 'inc/.htaccess'
if (Test-Path -LiteralPath $incHt) {
    $t = Get-Text -Path $incHt
    if ($t -match 'Require all denied' -or $t -match 'Deny from all') {
        Add-Result -Id 'HTP-1' -Name 'inc/.htaccess denies direct web access' -Pass $true -Detail ''
    } else {
        Add-Result -Id 'HTP-1' -Name 'inc/.htaccess denies direct web access' -Pass $false -Detail 'no deny directive found'
    }
} else {
    Add-Result -Id 'HTP-1' -Name 'inc/.htaccess denies direct web access' -Pass $false -Detail 'inc/.htaccess not found'
}

# ---------------------------------------------------------------------------
# SUMMARY
# ---------------------------------------------------------------------------
Write-Host ''
Write-Host '=========================================' -ForegroundColor Cyan
$pass = @($script:Results | Where-Object { $_.Pass }).Count
$fail = @($script:Results | Where-Object { -not $_.Pass }).Count
$total = $script:Results.Count
Write-Host ("SUMMARY: {0} passed, {1} failed, {2} total" -f $pass, $fail, $total) -ForegroundColor Cyan
Write-Host '=========================================' -ForegroundColor Cyan
foreach ($r in $script:Results) {
    $tag = if ($r.Pass) { 'PASS' } else { 'FAIL' }
    Write-Host ("  [{0}] {1} {2}" -f $tag, $r.Id, $r.Name)
}
if ($fail -gt 0) {
    Write-Host ''
    Write-Host "FAILED CHECKS:" -ForegroundColor Red
    foreach ($r in @($script:Results | Where-Object { -not $_.Pass })) {
        Write-Host ("  {0}: {1}" -f $r.Id, $r.Detail) -ForegroundColor Red
    }
    exit 1
}
exit 0