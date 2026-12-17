<#
.SYNOPSIS
    Securely configures local MySQL credentials in .env (without echoing passwords),
    backs up any existing gmu_fuel_management database, inspects exact table row counts,
    runs idempotent schema/seed SQL without overwriting existing data, and verifies
    PHP <-> MySQL and Flutter Web <-> PHP <-> MySQL end-to-end.
#>

param(
    [switch]$UseEnv,
    [switch]$ApproveImport
)

$ErrorActionPreference = 'Stop'

$scriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$phpBackendDir = Split-Path -Parent $scriptDir
$projectRoot = Split-Path -Parent $phpBackendDir
$envFile = Join-Path $projectRoot '.env'
$envExampleFile = Join-Path $projectRoot '.env.example'
$backupDir = Join-Path $projectRoot 'backups'

function Resolve-MySqlTool {
    param(
        [Parameter(Mandatory = $true)]
        [string]$ExeName
    )

    $searchDirs = New-Object System.Collections.Generic.List[string]
    if (-not [string]::IsNullOrWhiteSpace($env:MYSQL_BIN)) {
        $searchDirs.Add($env:MYSQL_BIN.Trim())
    }
    foreach ($root in @('C:\Program Files\MySQL', 'C:\Program Files (x86)\MySQL')) {
        if (Test-Path $root) {
            Get-ChildItem -Path $root -Directory -Filter 'MySQL Server*' -ErrorAction SilentlyContinue |
                Sort-Object Name -Descending |
                ForEach-Object {
                    $searchDirs.Add((Join-Path $_.FullName 'bin'))
                }
        }
    }

    foreach ($dir in $searchDirs) {
        if ([string]::IsNullOrWhiteSpace($dir)) { continue }
        $candidate = Join-Path $dir $ExeName
        if (Test-Path $candidate -PathType Leaf) {
            return (Resolve-Path $candidate).Path
        }
    }

    $cmd = Get-Command $ExeName -ErrorAction SilentlyContinue
    if ($cmd -and -not [string]::IsNullOrWhiteSpace($cmd.Source) -and (Test-Path $cmd.Source -PathType Leaf)) {
        return $cmd.Source
    }

    return $null
}

$mysqlExe = Resolve-MySqlTool -ExeName 'mysql.exe'
if ([string]::IsNullOrWhiteSpace($mysqlExe) -or -not (Test-Path $mysqlExe -PathType Leaf)) {
    throw "mysql.exe not found. Ensure MySQL Community Server 8.0+ is installed (for example under 'C:\Program Files\MySQL\MySQL Server 8.0\bin') or add its bin directory to PATH."
}

$mysqldumpExe = Join-Path (Split-Path -Parent $mysqlExe) 'mysqldump.exe'
if (-not (Test-Path $mysqldumpExe -PathType Leaf)) {
    $mysqldumpExe = Resolve-MySqlTool -ExeName 'mysqldump.exe'
}
if ([string]::IsNullOrWhiteSpace($mysqldumpExe) -or -not (Test-Path $mysqldumpExe -PathType Leaf)) {
    throw "mysqldump.exe not found alongside '$mysqlExe' or in PATH. Please verify the MySQL Server installation includes mysqldump.exe."
}

$phpCmd = Get-Command php.exe -ErrorAction SilentlyContinue
if ($phpCmd) {
    $phpExe = $phpCmd.Source
} elseif (Test-Path "$env:LOCALAPPDATA\Microsoft\WinGet\Links\php.exe") {
    $phpExe = "$env:LOCALAPPDATA\Microsoft\WinGet\Links\php.exe"
} else {
    $foundPhp = Get-ChildItem -Path "$env:LOCALAPPDATA\Microsoft\WinGet\Packages" -Filter 'php.exe' -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($foundPhp) { $phpExe = $foundPhp.FullName } else { throw 'php.exe not found. Install PHP 8.2+ first.' }
}

function Format-MyCnfValue([string]$val) {
    $escaped = $val.Replace('\', '\\').Replace('"', '\"')
    return '"' + $escaped + '"'
}

function Test-PortInUse([int]$port) {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $client.BeginConnect('127.0.0.1', $port, $null, $null)
        $connected = $iar.AsyncWaitHandle.WaitOne(250, $false)
        if ($connected -and $client.Connected) {
            $client.EndConnect($iar)
            return $true
        }
        return $false
    } catch {
        return $false
    } finally {
        $client.Close()
    }
}

Write-Host '======================================================================' -ForegroundColor Cyan
Write-Host ' College Bus Fuel Management - Secure Local MySQL Setup & Verify' -ForegroundColor Cyan
Write-Host '======================================================================' -ForegroundColor Cyan
Write-Host ''

if ((Test-PortInUse 5000) -or (Test-PortInUse 3000)) {
    $testApiPort = 5051
    $testWebPort = 3051
} else {
    $testApiPort = 5000
    $testWebPort = 3000
}

if ($UseEnv) {
    if (-not (Test-Path $envFile)) {
        throw "Cannot use -UseEnv because $envFile does not exist."
    }
    $envMap = @{}
    foreach ($rawLine in (Get-Content $envFile -Encoding UTF8)) {
        $clean = $rawLine.TrimStart([char]0xFEFF).Trim()
        if ($clean -eq '' -or $clean.StartsWith('#')) { continue }
        $idx = $clean.IndexOf('=')
        if ($idx -gt 0) {
            $k = $clean.Substring(0, $idx).Trim()
            $v = $rawLine.TrimStart([char]0xFEFF).Substring($rawLine.TrimStart([char]0xFEFF).IndexOf('=') + 1)
            if ($k -notin @('MYSQL_PASSWORD', 'JWT_SECRET_KEY')) {
                $v = $v.Trim()
            } else {
                $v = $v.TrimEnd("`r", "`n")
            }
            if (($v.StartsWith('"') -and $v.EndsWith('"') -and $v.Length -ge 2) -or
                ($v.StartsWith("'") -and $v.EndsWith("'") -and $v.Length -ge 2)) {
                $v = $v.Substring(1, $v.Length - 2)
            }
            $envMap[$k] = $v
        }
    }
    $mysqlHost = if ([string]::IsNullOrWhiteSpace($envMap['MYSQL_HOST'])) { '127.0.0.1' } else { ([string]$envMap['MYSQL_HOST']).Trim() }
    $mysqlPort = if ([string]::IsNullOrWhiteSpace($envMap['MYSQL_PORT'])) { '3306' } else { ([string]$envMap['MYSQL_PORT']).Trim() }
    $mysqlUser = if ([string]::IsNullOrWhiteSpace($envMap['MYSQL_USER'])) { 'root' } else { ([string]$envMap['MYSQL_USER']).Trim() }
    $mysqlPass = if ($null -ne $envMap['MYSQL_PASSWORD']) { [string]$envMap['MYSQL_PASSWORD'] } else { '' }
    $mysqlDb   = if ([string]::IsNullOrWhiteSpace($envMap['MYSQL_DATABASE'])) { 'gmu_fuel_management' } else { ([string]$envMap['MYSQL_DATABASE']).Trim() }
    if ([string]::IsNullOrEmpty($mysqlPass)) {
        throw "MYSQL_PASSWORD is empty in $envFile. Enter it in .env or run without -UseEnv."
    }
    Write-Host "Using existing local MySQL settings from $envFile (user: $mysqlUser, host: $mysqlHost`:$mysqlPort, db: $mysqlDb)" -ForegroundColor Cyan
} else {
    $mysqlHost = ([string](Read-Host 'MySQL Host [127.0.0.1]')).Trim()
    if ([string]::IsNullOrWhiteSpace($mysqlHost)) { $mysqlHost = '127.0.0.1' }

    $mysqlPort = ([string](Read-Host 'MySQL Port [3306]')).Trim()
    if ([string]::IsNullOrWhiteSpace($mysqlPort)) { $mysqlPort = '3306' }

    $mysqlUser = ([string](Read-Host 'MySQL Username [root]')).Trim()
    if ([string]::IsNullOrWhiteSpace($mysqlUser)) { $mysqlUser = 'root' }

    $secPass = Read-Host 'MySQL Password (input hidden)' -AsSecureString
    $bstr = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($secPass)
    $mysqlPass = [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($bstr)
    [System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)

    $mysqlDb = 'gmu_fuel_management'
}

# Temporary MySQL option file with quoted values so special chars (#, \, ", spaces) work and password never appears on CLI
$tmpCfg = [System.IO.Path]::GetTempFileName()
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
try {
    # Restrict NTFS ACL to current Windows user only BEFORE writing any credentials
    $currentUserSid = [System.Security.Principal.WindowsIdentity]::GetCurrent().User
    $acl = New-Object System.Security.AccessControl.FileSecurity
    $acl.SetAccessRuleProtection($true, $false)
    $accessRule = New-Object System.Security.AccessControl.FileSystemAccessRule(
        $currentUserSid,
        [System.Security.AccessControl.FileSystemRights]::FullControl,
        [System.Security.AccessControl.AccessControlType]::Allow
    )
    $acl.SetAccessRule($accessRule)
    Set-Acl -Path $tmpCfg -AclObject $acl

    $cfgContent = @(
        '[client]'
        "host=$(Format-MyCnfValue $mysqlHost)"
        "port=$mysqlPort"
        "user=$(Format-MyCnfValue $mysqlUser)"
        "password=$(Format-MyCnfValue $mysqlPass)"
        'default-character-set=utf8mb4'
    )
    [System.IO.File]::WriteAllLines($tmpCfg, $cfgContent, $utf8NoBom)

    Write-Host "`n[1/6] Testing MySQL connection..." -ForegroundColor Yellow
    $pingOut = & $mysqlExe "--defaults-extra-file=$tmpCfg" -e "SELECT VERSION() AS mysql_version;" 2>&1
    if ($LASTEXITCODE -ne 0) {
        Write-Host "[ERROR] Could not connect to MySQL as '$mysqlUser'@'$mysqlHost`:$mysqlPort'." -ForegroundColor Red
        Write-Host $pingOut
        exit 1
    }
    Write-Host ($pingOut | Out-String).Trim() -ForegroundColor Green

    # Save credentials to local .env (UTF-8 without BOM; never printed)
    if (-not (Test-Path $envFile) -and (Test-Path $envExampleFile)) {
        Copy-Item $envExampleFile $envFile
    }
    $envLines = if (Test-Path $envFile) { Get-Content $envFile -Encoding UTF8 } else { @() }
    $updates = @{
        'MYSQL_HOST'     = $mysqlHost
        'MYSQL_PORT'     = $mysqlPort
        'MYSQL_USER'     = $mysqlUser
        'MYSQL_PASSWORD' = $mysqlPass
        'MYSQL_DATABASE' = $mysqlDb
    }
    $newLines = New-Object System.Collections.Generic.List[string]
    $seenKeys = @{}
    foreach ($line in $envLines) {
        $cleanLine = $line.TrimStart([char]0xFEFF)
        $matched = $false
        foreach ($k in $updates.Keys) {
            if ($cleanLine -match "^\s*$k\s*=") {
                $newLines.Add("$k=$($updates[$k])")
                $seenKeys[$k] = $true
                $matched = $true
                break
            }
        }
        if (-not $matched) { $newLines.Add($cleanLine) }
    }
    foreach ($k in $updates.Keys) {
        if (-not $seenKeys.ContainsKey($k)) {
            $newLines.Add("$k=$($updates[$k])")
        }
    }
    [System.IO.File]::WriteAllLines($envFile, $newLines, $utf8NoBom)
    Write-Host "[OK] Updated local $envFile safely." -ForegroundColor Green

    # Step 2: Check if gmu_fuel_management exists, back up, and inspect exact row counts
    Write-Host "`n[2/6] Checking existing '$mysqlDb' database..." -ForegroundColor Yellow
    if ([string]::IsNullOrWhiteSpace($mysqlExe) -or -not (Test-Path $mysqlExe -PathType Leaf)) {
        throw "mysql.exe is unavailable at '$mysqlExe'. Cannot inspect database '$mysqlDb'."
    }
    $dbCheckOut = & $mysqlExe "--defaults-extra-file=$tmpCfg" -N -B -e "SHOW DATABASES LIKE '$mysqlDb';" 2>&1
    if ($LASTEXITCODE -ne 0) {
        $errText = ($dbCheckOut | Out-String).Trim()
        throw "Failed checking whether database '$mysqlDb' exists (exit code $LASTEXITCODE): $errText"
    }
    $dbExists = (($dbCheckOut | Out-String)).Trim()
    if ($dbExists -eq $mysqlDb) {
        if (-not (Test-Path $backupDir)) { New-Item -ItemType Directory -Path $backupDir | Out-Null }
        $ts = Get-Date -Format 'yyyyMMdd_HHmmss'
        $backupFile = Join-Path $backupDir "${mysqlDb}_backup_${ts}.sql"

        Write-Host "  -> Backing up existing database to: $backupFile" -ForegroundColor Cyan
        & $mysqldumpExe "--defaults-extra-file=$tmpCfg" --default-character-set=utf8mb4 --hex-blob --single-transaction --routines --triggers --databases $mysqlDb --result-file="$backupFile"
        if ($LASTEXITCODE -ne 0 -or -not (Test-Path $backupFile) -or (Get-Item $backupFile).Length -le 0) {
            throw 'Backup failed or produced an empty file. Aborting before any schema changes.'
        }
        $backupSizeKb = [math]::Round((Get-Item $backupFile).Length / 1024, 2)
        Write-Host "  -> Backup completed successfully ($backupSizeKb KB)." -ForegroundColor Green

        Write-Host "`n[3/6] Inspecting existing tables and exact row counts (before schema/seed):" -ForegroundColor Yellow
        $tableOut = & $mysqlExe "--defaults-extra-file=$tmpCfg" -N -B -e "SELECT table_name FROM information_schema.tables WHERE table_schema = '$mysqlDb' ORDER BY table_name;" 2>&1
        if ($LASTEXITCODE -ne 0) {
            $errText = ($tableOut | Out-String).Trim()
            throw "Failed inspecting existing tables (exit code $LASTEXITCODE): $errText"
        }
        $tableNames = @($tableOut | ForEach-Object { ([string]$_).Trim() } | Where-Object { $_ -ne '' })
        if ($tableNames.Count -eq 0) {
            Write-Host "     (0 existing tables found in '$mysqlDb')" -ForegroundColor Cyan
        } else {
            foreach ($t in $tableNames) {
                $cntOut = & $mysqlExe "--defaults-extra-file=$tmpCfg" -N -B -e "SELECT COUNT(*) FROM ``$mysqlDb``.``$t``;" 2>&1
                if ($LASTEXITCODE -ne 0) {
                    $errText = ($cntOut | Out-String).Trim()
                    throw "Failed counting rows in '$mysqlDb.$t' (exit code $LASTEXITCODE): $errText"
                }
                $cnt = (($cntOut | Out-String)).Trim()
                Write-Host ("     - {0,-28} {1} rows" -f $t, $cnt)
            }
        }
    } else {
        Write-Host "  -> Database '$mysqlDb' does not exist yet; will create it cleanly." -ForegroundColor Cyan
    }

    # Step 4: Require verified backup + explicit user approval before running schema.sql / seed.sql
    if (-not $ApproveImport) {
        $confirm = ([string](Read-Host "`n[4/6] Verified backup/inspection complete. Type YES to apply idempotent schema.sql and seed.sql (anything else aborts safely)")).Trim()
        if ($confirm -ne 'YES') {
            Write-Host '  -> Import skipped as requested (no schema or seed changes were made).' -ForegroundColor Yellow
            exit 0
        }
    }
    Write-Host "`n[4/6] Applying idempotent schema.sql and seed.sql..." -ForegroundColor Yellow
    $schemaPath = Join-Path $phpBackendDir 'database\schema.sql'
    $seedPath = Join-Path $phpBackendDir 'database\seed.sql'

    $schemaProc = Start-Process -FilePath $mysqlExe -ArgumentList "`"--defaults-extra-file=$tmpCfg`"", '--default-character-set=utf8mb4' -RedirectStandardInput $schemaPath -Wait -NoNewWindow -PassThru
    if ($schemaProc.ExitCode -ne 0) { throw "Failed importing schema.sql (exit code $($schemaProc.ExitCode))" }
    $seedProc = Start-Process -FilePath $mysqlExe -ArgumentList "`"--defaults-extra-file=$tmpCfg`"", '--default-character-set=utf8mb4' -RedirectStandardInput $seedPath -Wait -NoNewWindow -PassThru
    if ($seedProc.ExitCode -ne 0) { throw "Failed importing seed.sql (exit code $($seedProc.ExitCode))" }
    Write-Host '  -> Schema & seed applied safely (existing data preserved).' -ForegroundColor Green

    # Step 5: Verify PHP PDO connection & run parity_test.php + Flutter Web proxy check
    Write-Host "`n[5/6] Starting temporary PHP backend (:$testApiPort) & Flutter Web server (:$testWebPort)..." -ForegroundColor Yellow
    $prevPortEnv = $env:PORT
    $env:PORT = "$testApiPort"
    $apiProc = $null
    $webProc = $null

    try {
        $apiProc = Start-Process -FilePath $phpExe -WorkingDirectory $phpBackendDir -ArgumentList '-S', "127.0.0.1:$testApiPort", '-t', 'public', 'public/index.php' -PassThru -WindowStyle Hidden
        $webDir = Join-Path $projectRoot 'flutter_web\build\web'
        $webProc = Start-Process -FilePath $phpExe -WorkingDirectory $phpBackendDir -ArgumentList '-S', "127.0.0.1:$testWebPort", '-t', "`"$webDir`"", 'public/web_router.php' -PassThru -WindowStyle Hidden

        $ProgressPreference = 'SilentlyContinue'
        $ready = $false
        for ($i = 0; $i -lt 20; $i++) {
            Start-Sleep -Milliseconds 250
            try {
                $probe = Invoke-WebRequest -Uri "http://127.0.0.1:$testApiPort/api/health" -UseBasicParsing -TimeoutSec 2
                if ($probe.StatusCode -eq 200) { $ready = $true; break }
            } catch {}
        }
        if (-not $ready) {
            throw "PHP backend server failed to become ready on 127.0.0.1:$testApiPort."
        }

        $webHtml = Invoke-WebRequest -Uri "http://127.0.0.1:$testWebPort/" -UseBasicParsing -TimeoutSec 10
        $webJs = Invoke-WebRequest -Uri "http://127.0.0.1:$testWebPort/main.dart.js" -UseBasicParsing -TimeoutSec 10
        $proxyHealth = Invoke-WebRequest -Uri "http://127.0.0.1:$testWebPort/api/health" -UseBasicParsing -TimeoutSec 10
        $proxySetup = Invoke-WebRequest -Uri "http://127.0.0.1:$testWebPort/api/auth/setup-status" -UseBasicParsing -TimeoutSec 10
        Write-Host "  -> Flutter Web index.html (port $testWebPort): HTTP $($webHtml.StatusCode)" -ForegroundColor Green
        Write-Host "  -> Flutter Web main.dart.js (port $testWebPort): HTTP $($webJs.StatusCode) ($($webJs.RawContentLength) bytes)" -ForegroundColor Green
        Write-Host "  -> Flutter Proxy -> PHP -> MySQL (/api/health): HTTP $($proxyHealth.StatusCode) $($proxyHealth.Content)" -ForegroundColor Green
        Write-Host "  -> Flutter Proxy -> PHP -> MySQL (/api/auth/setup-status): HTTP $($proxySetup.StatusCode) $($proxySetup.Content)" -ForegroundColor Green

        Write-Host "`n[6/6] Running full PHP + MySQL API parity & workflow test suite..." -ForegroundColor Yellow
        $testPath = Join-Path $phpBackendDir 'tests\parity_test.php'
        & $phpExe $testPath
        if ($LASTEXITCODE -ne 0) {
            throw 'One or more tests in parity_test.php failed.'
        }
    } finally {
        $env:PORT = $prevPortEnv
        if ($null -ne $apiProc) {
            Stop-Process -Id $apiProc.Id -Force -ErrorAction SilentlyContinue
        }
        if ($null -ne $webProc) {
            Stop-Process -Id $webProc.Id -Force -ErrorAction SilentlyContinue
        }
    }

    Write-Host "`n======================================================================" -ForegroundColor Green
    Write-Host ' ALL CHECKS PASSED: Flutter + PHP 8.3 + Local MySQL Verified!' -ForegroundColor Green
    Write-Host '======================================================================' -ForegroundColor Green
} finally {
    if (Test-Path $tmpCfg) { Remove-Item $tmpCfg -Force -ErrorAction SilentlyContinue }
    $mysqlPass = $null
}
