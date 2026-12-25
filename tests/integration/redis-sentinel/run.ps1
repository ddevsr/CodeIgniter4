param(
    [Parameter(Mandatory)]
    [ValidateSet('redis', 'predis')]
    [string] $Handler,

    [string] $RuntimeDirectory = (Join-Path ([System.IO.Path]::GetTempPath()) 'ci4-sentinel')
)

$ErrorActionPreference = 'Stop'
$RuntimeDirectory = [System.IO.Path]::GetFullPath($RuntimeDirectory)
New-Item -ItemType Directory -Path $RuntimeDirectory -Force | Out-Null

function Get-TestArchive([string] $Name, [string] $Url) {
    $archive = Join-Path $RuntimeDirectory "$Name.zip"
    $destination = Join-Path $RuntimeDirectory $Name

    if (-not (Test-Path -LiteralPath $destination)) {
        curl.exe --fail --location --silent --show-error --retry 2 --max-time 90 $Url -o $archive
        if ($LASTEXITCODE -ne 0) {
            throw "Failed to download $Name"
        }
        Expand-Archive -LiteralPath $archive -DestinationPath $destination
    }
}

Get-TestArchive 'franken' 'https://github.com/php/frankenphp/releases/download/v1.14.3/frankenphp-windows-x86_64.zip'
Get-TestArchive 'redis' 'https://github.com/redis-windows/redis-windows/releases/download/8.12.2/Redis-8.12.2-Windows-x64-msys2.zip'
Get-TestArchive 'phpredis' 'https://github.com/phpredis/phpredis/releases/download/6.4.0/php_redis-6.4.0-8.6-ts-vs18-x86_64.zip'

$extension = Get-ChildItem -LiteralPath (Join-Path $RuntimeDirectory 'phpredis') -Filter 'php_redis*.dll'
Copy-Item -LiteralPath $extension.FullName -Destination (Join-Path $RuntimeDirectory 'franken/ext/php_redis.dll') -Force

$franken = Join-Path $RuntimeDirectory 'franken/frankenphp.exe'
& $franken version
if ($LASTEXITCODE -ne 0) {
    throw 'FrankenPHP failed to start.'
}

python "$PSScriptRoot/run.py" $Handler $RuntimeDirectory
exit $LASTEXITCODE
