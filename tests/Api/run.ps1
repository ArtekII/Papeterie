param([ValidateSet('RecordV1', 'Test')][string]$Mode = 'Test')
$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$gitBash = Join-Path $env:ProgramFiles 'Git/bin/bash.exe'
if (!(Test-Path -LiteralPath $gitBash)) { throw 'Git Bash is required for tests/v1.sh and tests/v2.sh.' }
$phpPath = (Get-Command php -ErrorAction Stop).Source
$runRelative = 'app/cache/api-test-' + [guid]::NewGuid().ToString('N')
$variableNames = @('PAPETERIE_API_TEST_DIR', 'PAPETERIE_API_TEST_TOKEN', 'API_TEST_URL', 'API_TOKEN')
$previousValues = @{}
foreach ($name in $variableNames) { $previousValues[$name] = [Environment]::GetEnvironmentVariable($name, 'Process') }
Push-Location $projectRoot
try {
    $env:PAPETERIE_API_TEST_TOKEN = [guid]::NewGuid().ToString('N')
    $env:API_TOKEN = $env:PAPETERIE_API_TEST_TOKEN
    $versions = if ($Mode -eq 'RecordV1') { @('v1') } else { @('v1', 'v2') }
    foreach ($version in $versions) {
        $directory = Join-Path $projectRoot "$runRelative/$version"
        New-Item -ItemType Directory -Path $directory -Force | Out-Null
        $env:PAPETERIE_API_TEST_DIR = $directory
        $listener = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0)
        $listener.Start()
        $port = $listener.LocalEndpoint.Port
        $listener.Stop()
        $env:API_TEST_URL = "http://127.0.0.1:$port"
        $routerPath = Join-Path $PSScriptRoot 'router.php'
        $server = Start-Process -FilePath $phpPath -ArgumentList @('-S', "127.0.0.1:$port", '-t', 'public', ('"' + $routerPath + '"')) `
            -WorkingDirectory $projectRoot -WindowStyle Hidden -PassThru `
            -RedirectStandardOutput (Join-Path $directory 'server.log') -RedirectStandardError (Join-Path $directory 'server-error.log')
        $client = New-Object System.Net.WebClient
        $client.Headers['Authorization'] = 'Bearer ' + $env:API_TOKEN
        try {
            $ready = $false
            for ($attempt = 0; $attempt -lt 30; $attempt++) {
                try { $null = $client.DownloadString($env:API_TEST_URL + '/api/v1/commandes'); $ready = $true; break }
                catch { Start-Sleep -Milliseconds 100 }
            }
            if (!$ready) { throw 'Isolated API server did not start; inspect its logs in app/cache.' }
            if ($version -eq 'v1') {
                $scriptMode = if ($Mode -eq 'RecordV1') { 'record' } else { 'compare' }
                & $gitBash tests/v1.sh $scriptMode "$runRelative/$version"
            } else {
                & $gitBash tests/v2.sh "$runRelative/$version"
            }
            if ($LASTEXITCODE -ne 0) { throw "$version HTTP tests failed." }
        } finally {
            $client.Dispose()
            if (!$server.HasExited) { Stop-Process -Id $server.Id }
        }
    }
    Write-Output "HTTP results: $runRelative"
} finally {
    foreach ($name in $variableNames) { [Environment]::SetEnvironmentVariable($name, $previousValues[$name], 'Process') }
    Pop-Location
}
