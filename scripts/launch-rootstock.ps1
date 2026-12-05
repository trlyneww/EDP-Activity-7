param(
    [switch]$NoBrowser
)

$ErrorActionPreference = 'Stop'
$ProjectDir = 'c:\Github\EDP-Activity-7'
$AppUrl = 'http://127.0.0.1:8000'
$HealthUrl = "$AppUrl/up"
$ChromeCandidates = @(
    "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
    "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
    "$env:LocalAppData\Google\Chrome\Application\chrome.exe"
)

function Test-PortListening {
    param([string]$HostName = '127.0.0.1', [int]$Port = 8000)
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $client.BeginConnect($HostName, $Port, $null, $null)
        if ($iar.AsyncWaitHandle.WaitOne(300)) {
            $client.EndConnect($iar)
            return $true
        }
        return $false
    } catch {
        return $false
    } finally {
        $client.Dispose()
    }
}

function Resolve-PhpExecutable {
    $candidates = @(
        'C:\Users\crljs\.config\herd\bin\php84\php.exe',
        'C:\Users\crljs\.config\herd\bin\php.bat'
    )
    foreach ($candidate in $candidates) {
        if (Test-Path $candidate) { return $candidate }
    }
    $cmd = Get-Command php -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    throw 'PHP executable not found.'
}

if (-not (Test-PortListening -HostName '127.0.0.1' -Port 8000)) {
    $phpExe = Resolve-PhpExecutable
    $logDir = Join-Path $ProjectDir 'storage\logs'
    if (-not (Test-Path $logDir)) {
        New-Item -ItemType Directory -Force -Path $logDir | Out-Null
    }
    $stdoutLog = Join-Path $logDir 'serve-stdout.log'
    $stderrLog = Join-Path $logDir 'serve-stderr.log'

    Start-Process -FilePath $phpExe `
        -ArgumentList 'artisan', 'serve', '--host=127.0.0.1', '--port=8000' `
        -WorkingDirectory $ProjectDir `
        -WindowStyle Hidden `
        -RedirectStandardOutput $stdoutLog `
        -RedirectStandardError $stderrLog | Out-Null

    $deadline = (Get-Date).AddSeconds(15)
    $ready = $false
    while ((Get-Date) -lt $deadline) {
        try {
            $resp = Invoke-WebRequest -Uri $HealthUrl -UseBasicParsing -TimeoutSec 2
            if ($resp.StatusCode -eq 200) {
                $ready = $true
                break
            }
        } catch {
            Start-Sleep -Milliseconds 350
        }
    }

    if (-not $ready) {
        throw "RootStock server did not become ready at $HealthUrl within 15 seconds."
    }
}

if (-not $NoBrowser) {
    $chrome = $ChromeCandidates | Where-Object { Test-Path $_ } | Select-Object -First 1
    if ($chrome) {
        Start-Process -FilePath $chrome -ArgumentList $AppUrl | Out-Null
    } else {
        Start-Process $AppUrl | Out-Null
    }
}
