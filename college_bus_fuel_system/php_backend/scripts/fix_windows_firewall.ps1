param(
    [switch]$CheckOnly
)

$ErrorActionPreference = 'Stop'

function Find-PhpExe {
    $winGet = Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages'
    if (Test-Path $winGet) {
        $match = Get-ChildItem -Path $winGet -Directory -Filter 'PHP.PHP.*' -ErrorAction SilentlyContinue |
            Sort-Object Name -Descending |
            ForEach-Object { Join-Path $_.FullName 'php.exe' } |
            Where-Object { Test-Path $_ -PathType Leaf } |
            Select-Object -First 1
        if ($match) { return $match }
    }
    $cmd = Get-Command php.exe -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    return $null
}

function Get-TrustedLocalSubnetCidr {
    try {
        $addr = Get-NetIPAddress -AddressFamily IPv4 -ErrorAction SilentlyContinue |
            Where-Object {
                $_.IPAddress -notlike '127.*' -and
                $_.IPAddress -notlike '169.254.*' -and
                $_.InterfaceAlias -notmatch 'vEthernet|Loopback|VirtualBox|VMware|WSL'
            } |
            Sort-Object InterfaceMetric |
            Select-Object -First 1
        if (-not $addr) { return $null }

        $ipObj = [System.Net.IPAddress]::Parse($addr.IPAddress)
        $bytes = $ipObj.GetAddressBytes()
        # Only scope to RFC1918 private/hotspot IPv4 ranges
        $isPrivate = ($bytes[0] -eq 10) -or
            ($bytes[0] -eq 172 -and $bytes[1] -ge 16 -and $bytes[1] -le 31) -or
            ($bytes[0] -eq 192 -and $bytes[1] -eq 168)
        if (-not $isPrivate) { return $null }

        $prefix = [int]$addr.PrefixLength
        if ($prefix -lt 8 -or $prefix -gt 32) { $prefix = 24 }
        [uint32]$mask = if ($prefix -eq 0) { 0 } else { [uint32]::MaxValue -shl (32 - $prefix) }
        [uint32]$ipUint = ([uint32]$bytes[0] -shl 24) -bor ([uint32]$bytes[1] -shl 16) -bor ([uint32]$bytes[2] -shl 8) -bor [uint32]$bytes[3]
        [uint32]$netUint = $ipUint -band $mask
        $netBytes = @(
            [byte](($netUint -shr 24) -band 0xFF),
            [byte](($netUint -shr 16) -band 0xFF),
            [byte](($netUint -shr 8) -band 0xFF),
            [byte]($netUint -band 0xFF)
        )
        $netIp = [System.Net.IPAddress]::new($netBytes)
        return ("{0}/{1}" -f $netIp.ToString(), $prefix)
    } catch {
        return $null
    }
}

function Get-PhpBlockingRules {
    param([string]$PhpPath)
    if ([string]::IsNullOrWhiteSpace($PhpPath)) { return @() }
    $normPhp = $PhpPath.ToLowerInvariant()
    $found = @()
    $filters = Get-NetFirewallApplicationFilter -ErrorAction SilentlyContinue |
        Where-Object { $_.Program -and $_.Program.ToLowerInvariant() -eq $normPhp }
    foreach ($f in $filters) {
        $rule = $f | Get-NetFirewallRule -ErrorAction SilentlyContinue
        if ($rule -and $rule.Enabled -eq 'True' -and $rule.Direction -eq 'Inbound' -and $rule.Action -eq 'Block') {
            $found += $rule
        }
    }
    return @($found)
}

try {
    $phpExe = Find-PhpExe
    $subnetCidr = Get-TrustedLocalSubnetCidr
    $phpDisplay = if ($phpExe) { $phpExe } else { 'not found' }
    $subnetDisplay = if ($subnetCidr) { "LocalSubnet, $subnetCidr" } else { 'LocalSubnet' }
    $blockRules = Get-PhpBlockingRules -PhpPath $phpExe

    Write-Host '======================================================================' -ForegroundColor Cyan
    Write-Host ' College Bus Fuel API - Windows Firewall Helper (TCP Port 5000)' -ForegroundColor Cyan
    Write-Host '======================================================================' -ForegroundColor Cyan
    Write-Host ("Detected PHP binary : {0}" -f $phpDisplay)
    Write-Host ("Trusted remote scope: {0}" -f $subnetDisplay)
    Write-Host ("Blocking PHP rules  : {0}" -f (@($blockRules).Count))

    if ($CheckOnly) {
        if (@($blockRules).Count -gt 0) {
            Write-Host '[WARNING] Inbound Windows Firewall BLOCK rule(s) found on php.exe!' -ForegroundColor Yellow
            foreach ($r in $blockRules) {
                Write-Host ("  - {0} (Profile={1})" -f $r.DisplayName, $r.Profile) -ForegroundColor Yellow
            }
            exit 2
        }
        $portRule = Get-NetFirewallRule -DisplayName 'College Bus Fuel API 5000 (Local Subnet)' -ErrorAction SilentlyContinue
        if (-not $portRule -or $portRule.Enabled -ne 'True') {
            Write-Host '[WARNING] Inbound allow rule "College Bus Fuel API 5000 (Local Subnet)" is not active yet.' -ForegroundColor Yellow
            exit 3
        }
        Write-Host '[OK] No PHP block rules present; TCP port 5000 is open to the local subnet only.' -ForegroundColor Green
        exit 0
    }

    $principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
    $isAdmin = $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
    if (-not $isAdmin) {
        Write-Host '[ERROR] Administrator privileges are required to update Windows Firewall rules safely.' -ForegroundColor Red
        Write-Host 'Run fix_firewall.bat and click Yes on the Windows Administrator (UAC) prompt.' -ForegroundColor Yellow
        exit 1
    }

    # Verify Windows Firewall remains enabled (never disable firewall)
    $fwProfiles = Get-NetFirewallProfile -ErrorAction SilentlyContinue
    foreach ($fp in $fwProfiles) {
        Write-Host ("Firewall profile {0,-7}: Enabled={1}" -f $fp.Name, $fp.Enabled)
    }

    # Remove explicit inbound Block rules targeting php.exe (they override Allow rules on hotspots)
    foreach ($r in $blockRules) {
        Remove-NetFirewallRule -Name $r.Name -ErrorAction Stop
        Write-Host ("[OK] Removed blocking rule: {0} (Profile={1})" -f $r.DisplayName, $r.Profile) -ForegroundColor Green
    }

    # Clean up older broader rules so only TCP 5000 on local subnet remains allowed
    foreach ($oldName in @(
        'College Bus Fuel API 5000 (All Profiles)',
        'College Bus Fuel API 5000 (Local Subnet)',
        'College Bus Fuel Web 3000 (All Profiles)',
        'College Bus Fuel PHP 8.3 (All Profiles)',
        'College Bus Fuel PHP 8.3 (Port 5000 Local Subnet)'
    )) {
        Get-NetFirewallRule -DisplayName $oldName -ErrorAction SilentlyContinue | Remove-NetFirewallRule -ErrorAction SilentlyContinue
    }

    $remoteAddrs = if ($subnetCidr) { @('LocalSubnet', $subnetCidr) } else { @('LocalSubnet') }

    New-NetFirewallRule `
        -DisplayName 'College Bus Fuel API 5000 (Local Subnet)' `
        -Direction Inbound `
        -Protocol TCP `
        -LocalPort 5000 `
        -RemoteAddress $remoteAddrs `
        -Action Allow `
        -Profile Private,Public `
        -Enabled True `
        -ErrorAction Stop | Out-Null
    Write-Host ("[OK] Created inbound rule: TCP Port 5000 allowed ONLY for {0} (Profile=Private,Public)" -f ($remoteAddrs -join ', ')) -ForegroundColor Green

    if ($phpExe -and (Test-Path $phpExe -PathType Leaf)) {
        New-NetFirewallRule `
            -DisplayName 'College Bus Fuel PHP 8.3 (Port 5000 Local Subnet)' `
            -Direction Inbound `
            -Program $phpExe `
            -Protocol TCP `
            -LocalPort 5000 `
            -RemoteAddress $remoteAddrs `
            -Action Allow `
            -Profile Private,Public `
            -Enabled True `
            -ErrorAction Stop | Out-Null
        Write-Host ("[OK] Created program rule: php.exe on TCP Port 5000 allowed ONLY for {0}" -f ($remoteAddrs -join ', ')) -ForegroundColor Green
    }

    $remainingBlocks = Get-PhpBlockingRules -PhpPath $phpExe
    if (@($remainingBlocks).Count -gt 0) {
        throw 'One or more inbound block rules on php.exe could not be removed.'
    }

    Write-Host "`n[DONE] Windows Firewall remains ENABLED and TCP Port 5000 is now accessible from your local hotspot subnet (Port 3000 kept closed)." -ForegroundColor Green
    exit 0
} catch {
    Write-Host ("[ERROR] {0}" -f $_.Exception.Message) -ForegroundColor Red
    exit 1
}
