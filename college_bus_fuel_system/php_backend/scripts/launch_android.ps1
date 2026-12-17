param(
    [string]$DeviceId = ''
)

$ErrorActionPreference = 'Stop'

$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$PhpBackendDir = Split-Path -Parent $ScriptDir
$ProjectRoot = Split-Path -Parent $PhpBackendDir
$DriverAppDir = Join-Path $ProjectRoot 'driver_app'

function Find-FlutterExe {
    $cmd = Get-Command flutter.bat -ErrorAction SilentlyContinue
    if ($cmd -and (Test-Path $cmd.Source -PathType Leaf)) { return $cmd.Source }
    foreach ($p in @(
        'C:\flutter_windows_3.44.0-stable\flutter\bin\flutter.bat',
        'C:\flutter\bin\flutter.bat',
        (Join-Path $env:USERPROFILE 'flutter\bin\flutter.bat')
    )) {
        if ($p -and (Test-Path $p -PathType Leaf)) { return $p }
    }
    return $null
}

function Find-AndroidSdkTool {
    param(
        [string]$SubPath,
        [string]$ExeName
    )
    foreach ($sdkRoot in @($env:ANDROID_HOME, $env:ANDROID_SDK_ROOT, (Join-Path $env:LOCALAPPDATA 'Android\Sdk'))) {
        if ([string]::IsNullOrWhiteSpace($sdkRoot)) { continue }
        $candidate = Join-Path $sdkRoot $SubPath
        if (Test-Path $candidate -PathType Leaf) { return $candidate }
    }
    $cmd = Get-Command $ExeName -ErrorAction SilentlyContinue
    if ($cmd -and (Test-Path $cmd.Source -PathType Leaf)) { return $cmd.Source }
    return $null
}

function Get-ReadyAdbDevices {
    param([string]$AdbExe)
    $ready = New-Object System.Collections.Generic.List[string]
    $lines = & $AdbExe devices 2>$null
    foreach ($line in $lines) {
        if ($line -match '^([^\s]+)\s+device$') {
            $ready.Add($Matches[1])
        }
    }
    return $ready
}

$flutterExe = Find-FlutterExe
if (-not $flutterExe) {
    Write-Host '[ERROR] Flutter SDK (flutter.bat) not found in PATH.' -ForegroundColor Red
    exit 1
}

$adbExe = Find-AndroidSdkTool -SubPath 'platform-tools\adb.exe' -ExeName 'adb.exe'
$emulatorExe = Find-AndroidSdkTool -SubPath 'emulator\emulator.exe' -ExeName 'emulator.exe'

Write-Host '======================================================================' -ForegroundColor Cyan
Write-Host ' Launching Flutter Driver Mobile Application (Android)' -ForegroundColor Cyan
Write-Host '======================================================================' -ForegroundColor Cyan
Write-Host ("Using Flutter : {0}" -f $flutterExe)

$targetDevice = $DeviceId.Trim()

if ([string]::IsNullOrWhiteSpace($targetDevice)) {
    if (-not $adbExe) {
        Write-Host '[ERROR] adb.exe not found. Ensure Android SDK platform-tools are installed.' -ForegroundColor Red
        exit 1
    }

    $attached = Get-ReadyAdbDevices -AdbExe $adbExe
    if ($attached.Count -gt 0) {
        # Prefer physical USB phone if present, otherwise use running emulator
        $physical = $attached | Where-Object { $_ -notlike 'emulator-*' } | Select-Object -First 1
        $targetDevice = if ($physical) { $physical } else { $attached[0] }
        Write-Host ("Found connected Android device: {0}" -f $targetDevice) -ForegroundColor Green
    } else {
        Write-Host '[INFO] No running Android emulator or USB phone detected.' -ForegroundColor Yellow
        if (-not $emulatorExe) {
            Write-Host '[ERROR] Android emulator.exe not found. Connect a phone via USB or install Android Emulator.' -ForegroundColor Red
            exit 1
        }

        $avds = @(& $emulatorExe -list-avds 2>$null | ForEach-Object { ([string]$_).Trim() } | Where-Object { $_ -ne '' })
        if ($avds.Count -eq 0) {
            Write-Host '[ERROR] No Android Virtual Devices (AVDs) found and no USB phone connected.' -ForegroundColor Red
            Write-Host 'Create an AVD in Android Studio Device Manager or connect an Android phone with USB debugging.' -ForegroundColor Yellow
            exit 1
        }

        $avdToBoot = $avds[0]
        Write-Host ("Starting Android Emulator '{0}'..." -f $avdToBoot) -ForegroundColor Cyan
        Start-Process -FilePath $emulatorExe -ArgumentList @('-avd', $avdToBoot) | Out-Null

        Write-Host 'Waiting for Android emulator to finish booting...' -ForegroundColor Cyan
        $booted = $false
        for ($i = 0; $i -lt 45; $i++) {
            Start-Sleep -Seconds 2
            $nowReady = Get-ReadyAdbDevices -AdbExe $adbExe
            if ($nowReady.Count -gt 0) {
                $candidate = $nowReady[0]
                $bootFlag = (& $adbExe -s $candidate shell getprop sys.boot_completed 2>$null | Out-String).Trim()
                if ($bootFlag -eq '1') {
                    $targetDevice = $candidate
                    $booted = $true
                    break
                }
            }
        }

        if (-not $booted -or [string]::IsNullOrWhiteSpace($targetDevice)) {
            Write-Host '[ERROR] Timed out waiting for Android emulator to boot. Check Android Studio Device Manager.' -ForegroundColor Red
            exit 1
        }
        Write-Host ("Emulator booted and ready: {0}" -f $targetDevice) -ForegroundColor Green
    }
} else {
    Write-Host ("Using specified device: {0}" -f $targetDevice) -ForegroundColor Cyan
}

$backendListening = Get-NetTCPConnection -LocalPort 5000 -State Listen -ErrorAction SilentlyContinue
if (-not $backendListening) {
    Write-Host '[WARNING] PHP backend is not currently listening on port 5000.' -ForegroundColor Yellow
    Write-Host '          Start it in another terminal with: .\start_backend.bat' -ForegroundColor Yellow
}

Push-Location $DriverAppDir
try {
    $pkgCfg = Join-Path $DriverAppDir '.dart_tool\package_config.json'
    if (-not (Test-Path $pkgCfg)) {
        Write-Host '[INFO] Running flutter pub get...' -ForegroundColor Cyan
        & $flutterExe pub get
        if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
    }

    Write-Host ("Launching driver_app on {0}..." -f $targetDevice) -ForegroundColor Green
    & $flutterExe run -d $targetDevice
    exit $LASTEXITCODE
} finally {
    Pop-Location
}
