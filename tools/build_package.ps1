# Gera dist/tonerqr-<versão>.tar.gz sem arquivos de desenvolvimento e com dependências de produção.
# Uso (na raiz do plugin): powershell -File tools/build_package.ps1
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

$version = (Select-String -Path setup.php -Pattern "PLUGIN_TONERQR_VERSION', '([^']+)'").Matches[0].Groups[1].Value
$work = Join-Path ([IO.Path]::GetTempPath()) ("tonerqr_pkg_" + [guid]::NewGuid().ToString('N'))
$stage = Join-Path $work 'tonerqr'
New-Item -ItemType Directory -Path $stage | Out-Null

# Só o que vai para produção
foreach ($item in @('setup.php', 'hook.php', 'composer.json', 'composer.lock', 'README.md', 'src', 'front', 'ajax', 'templates', 'locales', 'public')) {
    Copy-Item -Path (Join-Path $root $item) -Destination $stage -Recurse
}
Get-ChildItem -Path $stage -Recurse -Force -Filter '.gitkeep' | Remove-Item -Force
Get-ChildItem -Path $stage -Recurse -Force -Include '*.pot', '*.po' | Where-Object { $_.Name -ne 'tonerqr.pot' } | Remove-Item -Force -ErrorAction SilentlyContinue

# Dependências de produção (sem phpunit)
docker run --rm -v "${stage}:/app" -w /app composer:2 install --no-dev --optimize-autoloader --no-interaction --prefer-dist
if ($LASTEXITCODE -ne 0) { throw 'composer install falhou' }

New-Item -ItemType Directory -Force -Path (Join-Path $root 'dist') | Out-Null
$out = Join-Path $root "dist/tonerqr-$version.tar.gz"
if (Test-Path $out) { Remove-Item $out -Force }
tar -czf $out -C $work tonerqr
if ($LASTEXITCODE -ne 0) { throw 'tar falhou' }

Remove-Item -Recurse -Force $work
Write-Output "Pacote gerado: $out"
