param(
    [Parameter(Mandatory = $true)]
    [ValidateSet('backend', 'web', 'stop')]
    [string]$Mode
)

$ErrorActionPreference = 'Stop'
$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$PhpBackendDir = Split-Path -Parent $ScriptDir
$ProjectRoot = Split-Path -Parent $PhpBackendDir
$PhpPublicDir = Join-Path $PhpBackendDir 'public'
$FlutterWebDir = Join-Path $ProjectRoot 'flutter_web'
$WebDistDir = Join-Path $FlutterWebDir 'build\web'

function Find-Php82Plus {
    $candidates = New-Object System.Collections.Generic.List[string]

    $winGetPackages = Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages'
    if (Test-Path $winGetPackages) {
        Get-ChildItem -Path $winGetPackages -Directory -Filter 'PHP.PHP.*' -ErrorAction SilentlyContinue |
            Sort-Object Name -Descending |
            ForEach-Object {
                $exe = Join-Path $_.FullName 'php.exe'
                if (Test-Path $exe) { $candidates.Add($exe) }
            }
    }

    $wherePhp = Get-Command php.exe -ErrorAction SilentlyContinue
    if ($wherePhp -and (Test-Path $wherePhp.Source)) { $candidates.Add($wherePhp.Source) }

    foreach ($p in @(
        (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Links\php.exe'),
        'C:\php\php.exe',
        'C:\xampp\php\php.exe'
    )) {
        if ($p -and (Test-Path $p)) { $candidates.Add($p) }
    }

    $seen = @{}
    foreach ($exe in $candidates) {
        if ($seen.ContainsKey($exe)) { continue }
        $seen[$exe] = $true
        try {
            $ver = & $exe -r "echo PHP_VERSION;" 2>$null
            if ($LASTEXITCODE -eq 0 -and $ver -match '^(\d+)\.(\d+)') {
                $major = [int]$Matches[1]
                $minor = [int]$Matches[2]
                if ($major -gt 8 -or ($major -eq 8 -and $minor -ge 2)) {
                    return @{ Path = $exe; Version = $ver }
                }
            }
        } catch {
            continue
        }
    }
    return $null
}

function Stop-ProjectPhpServers {
    param([int[]]$Ports = @(5000, 3000))

    $stoppedPids = New-Object System.Collections.Generic.HashSet[int]

    foreach ($port in $Ports) {
        $conns = Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue
        foreach ($c in $conns) {
            $procId = [int]$c.OwningProcess
            if ($procId -le 0) { continue }
            $proc = Get-Process -Id $procId -ErrorAction SilentlyContinue
            if ($proc -and $proc.ProcessName -ieq 'php') {
                try {
                    Stop-Process -Id $procId -Force -ErrorAction Stop
                    [void]$stoppedPids.Add($procId)
                } catch {}
            }
        }
    }

    $phpProcs = Get-CimInstance Win32_Process -Filter "Name = 'php.exe'" -ErrorAction SilentlyContinue
    foreach ($p in $phpProcs) {
        $cmd = [string]$p.CommandLine
        $matchesTarget = (($Ports -contains 5000) -and ($cmd -match 'public[/\\]index\.php')) -or
                         (($Ports -contains 3000) -and ($cmd -match 'public[/\\]web_router\.php'))
        if ($matchesTarget) {
            $procId = [int]$p.ProcessId
            if (-not $stoppedPids.Contains($procId)) {
                try {
                    Stop-Process -Id $procId -Force -ErrorAction Stop
                    [void]$stoppedPids.Add($procId)
                } catch {}
            }
        }
    }

    return @($stoppedPids)
}

function Get-LanIpv4 {
    try {
        $ips = Get-NetIPAddress -AddressFamily IPv4 -ErrorAction SilentlyContinue |
            Where-Object {
                $_.IPAddress -notlike '127.*' -and
                $_.IPAddress -notlike '169.254.*' -and
                $_.PrefixOrigin -ne 'WellKnown' -and
                $_.InterfaceAlias -notmatch 'vEthernet|Loopback|VirtualBox|VMware|WSL'
            } |
            Sort-Object InterfaceMetric
        if ($ips) {
            return ($ips | Select-Object -First 1 -ExpandProperty IPAddress)
        }
    } catch {}
    return $null
}

if ($Mode -eq 'stop') {
    $stopped = Stop-ProjectPhpServers -Ports @(5000, 3000)
    if ($stopped.Count -eq 0) {
        Write-Host '[INFO] No running project PHP servers found on ports 5000 or 3000.'
    } else {
        Write-Host ("[OK] Stopped project PHP server process(es): {0}" -f ($stopped -join ', '))
    }
    exit 0
}

$phpInfo = Find-Php82Plus
if (-not $phpInfo) {
    Write-Host '[ERROR] PHP 8.2+ CLI not found.' -ForegroundColor Red
    Write-Host 'Install via winget: winget install --id PHP.PHP.8.3 -e'
    exit 1
}

$phpExe = $phpInfo.Path
$phpVer = $phpInfo.Version
Write-Host ("Using PHP {0}: {1}" -f $phpVer, $phpExe)

function Start-PhpServerDualStack {
    param(
        [string]$PhpExe,
        [int]$Port,
        [string]$WorkingDir,
        [string]$DocRoot,
        [string]$RouterFile
    )

    $quotedDocRoot = '"{0}"' -f $DocRoot
    $quotedRouter = '"{0}"' -f $RouterFile
    $v6Proc = $null
    $v4Proc = $null
    try {
        $v6Proc = Start-Process -FilePath $PhpExe -WorkingDirectory $WorkingDir `
            -ArgumentList @('-S', "[::1]:$Port", '-t', $quotedDocRoot, $quotedRouter) -WindowStyle Hidden -PassThru
        $v4Proc = Start-Process -FilePath $PhpExe -WorkingDirectory $WorkingDir `
            -ArgumentList @('-S', "0.0.0.0:$Port", '-t', $quotedDocRoot, $quotedRouter) -NoNewWindow -PassThru
        Wait-Process -Id $v4Proc.Id
    } finally {
        foreach ($proc in @($v4Proc, $v6Proc)) {
            if ($proc -and -not $proc.HasExited) {
                try { Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue } catch {}
            }
        }
        [void](Stop-ProjectPhpServers -Ports @($Port))
    }
}

if ($Mode -eq 'backend') {
    $cleaned = Stop-ProjectPhpServers -Ports @(5000)
    if ($cleaned.Count -gt 0) {
        Write-Host ("[INFO] Stopped previous PHP API instance(s): {0}" -f ($cleaned -join ', '))
        Start-Sleep -Milliseconds 300
    }

    $router = Join-Path $PhpPublicDir 'index.php'
    $lanIp = Get-LanIpv4
    Write-Host '======================================================================'
    Write-Host ' College Bus Fuel Management System - PHP REST API (Port 5000)'
    Write-Host '======================================================================'
    Write-Host ' * Localhost API:   http://localhost:5000/api/health'
    Write-Host ' * Emulator API:    http://10.0.2.2:5000/api/health'
    if ($lanIp) {
        Write-Host (" * LAN Phone API:   http://{0}:5000/api/health" -f $lanIp)
    }
    Write-Host ' * Database:        Local MySQL Community Server (127.0.0.1:3306)'
    Write-Host ' Press Ctrl+C to stop both IPv4 and IPv6 backend listeners cleanly.'
    Write-Host '======================================================================'

    $fwHelper = Join-Path $ScriptDir 'fix_windows_firewall.ps1'
    if (Test-Path $fwHelper) {
        try {
            & $fwHelper -CheckOnly 2>$null
            if ($LASTEXITCODE -eq 2) {
                Write-Host '[WARNING] Windows Firewall has an inbound BLOCK rule on php.exe!' -ForegroundColor Yellow
                Write-Host '          Physical phones on hotspot/Wi-Fi cannot connect until you run: fix_firewall.bat' -ForegroundColor Yellow
            }
        } catch {}
    }

    Start-PhpServerDualStack -PhpExe $phpExe -Port 5000 -WorkingDir $PhpBackendDir -DocRoot $PhpPublicDir -RouterFile $router
    exit 0
}

if ($Mode -eq 'web') {
    $indexHtml = Join-Path $WebDistDir 'index.html'
    if (-not (Test-Path $indexHtml)) {
        Write-Host '[INFO] Flutter Web release bundle not found. Building now...'
        Push-Location $FlutterWebDir
        try {
            & flutter build web --release --no-pub
            if ($LASTEXITCODE -ne 0) {
                throw "flutter build web failed with exit code $LASTEXITCODE"
            }
        } finally {
            Pop-Location
        }
    }

    $cleaned = Stop-ProjectPhpServers -Ports @(3000)
    if ($cleaned.Count -gt 0) {
        Write-Host ("[INFO] Stopped previous PHP Web instance(s): {0}" -f ($cleaned -join ', '))
        Start-Sleep -Milliseconds 300
    }

    $router = Join-Path $PhpPublicDir 'web_router.php'
    Write-Host '======================================================================'
    Write-Host ' College Bus Fuel Management System - Flutter Web Portal (Port 3000)'
    Write-Host '======================================================================'
    Write-Host ' * Web Portal:      http://localhost:3000'
    Write-Host ' * Proxy Target:    http://127.0.0.1:5000/api/*'
    Write-Host ' Press Ctrl+C to stop both IPv4 and IPv6 web listeners cleanly.'
    Write-Host '======================================================================'

    Start-PhpServerDualStack -PhpExe $phpExe -Port 3000 -WorkingDir $PhpBackendDir -DocRoot $WebDistDir -RouterFile $router
    exit 0
}
