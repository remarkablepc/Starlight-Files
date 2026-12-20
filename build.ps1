param(
    [switch]$BumpPatch,
    [switch]$BumpMinor,
    [switch]$NoBump,
    [switch]$NoCommit,
    [switch]$NoPush,
    [switch]$DryRun,
    [string]$ChangelogNote = "Maintenance release"
)

$ErrorActionPreference = "Stop"
$root = $PSScriptRoot
$mainFile = Join-Path $root "starlight-files.php"
$content = Get-Content $mainFile -Raw
if ($content -match 'Version:\s*(\d+)\.(\d+)\.(\d+)') {
    $maj = [int]$Matches[1]; $min = [int]$Matches[2]; $pat = [int]$Matches[3]
} else { throw "Version header not found." }

if ($BumpMinor) { $min++; $pat = 0 }
elseif ($BumpPatch -or (-not $NoBump)) { $pat++ }
$newVer = "$maj.$min.$pat"

if (-not $DryRun -and -not $NoBump) {
    $content = $content -replace '(Version:\s*)\d+\.\d+\.\d+', "`${1}$newVer"
    $content = $content -replace "(define\(\s*'SLF_VERSION',\s*')[^']+(')", "`${1}$newVer`${2}"
    [System.IO.File]::WriteAllText($mainFile, $content, (New-Object System.Text.UTF8Encoding($false)))
    $readmeTxt = Join-Path $root "readme.txt"
    if (Test-Path $readmeTxt) {
        $rt = (Get-Content $readmeTxt -Raw) -replace '(Stable tag:\s*)\d+\.\d+\.\d+', "`${1}$newVer"
        [System.IO.File]::WriteAllText($readmeTxt, $rt, (New-Object System.Text.UTF8Encoding($false)))
    }
    $today = Get-Date -Format "yyyy-MM-dd"
    $clPath = Join-Path $root "CHANGELOG.md"
    $entry = "## v$newVer - $today`n- $ChangelogNote`n`n"
    $prev = if (Test-Path $clPath) { Get-Content $clPath -Raw } else { "# Changelog`n`n" }
    [System.IO.File]::WriteAllText($clPath, ($prev -replace '^(# Changelog\r?\n\r?\n)?', "# Changelog`n`n$entry"), (New-Object System.Text.UTF8Encoding($false)))
}

$distDir = Join-Path $root "dist"
$stageDir = Join-Path $distDir "starlight-files"
if (Test-Path $stageDir) { Remove-Item -Recurse -Force $stageDir }
New-Item -ItemType Directory -Force -Path $stageDir | Out-Null
foreach ($f in @("starlight-files.php", "uninstall.php", "readme.txt", "README.md", "LICENSE")) {
    $src = Join-Path $root $f
    if (Test-Path $src) { Copy-Item $src (Join-Path $stageDir $f) -Force }
}
$includesSrc = Join-Path $root "includes"
if (Test-Path $includesSrc) {
    Copy-Item $includesSrc (Join-Path $stageDir "includes") -Recurse -Force
}
$zipPath = Join-Path $distDir "starlight-files.zip"
if (Test-Path $zipPath) { Remove-Item -Force $zipPath }
Compress-Archive -Path $stageDir -DestinationPath $zipPath -Force
Write-Output "BUILT $zipPath (v$newVer)"

if (-not $DryRun -and -not $NoCommit -and -not $NoBump) {
    git -C $root add -A
    $dirty = git -C $root status --porcelain
    if ($dirty) {
        git -C $root commit -m "Release v$newVer"
    }
    git -C $root tag -f -a "v$newVer" -m "Release v$newVer"
    if (-not $NoPush) {
        git -C $root push origin main
        if ($LASTEXITCODE -eq 0) {
            git -C $root push origin "v$newVer" --force
            Write-Output "[OK] Pushed main and tag v$newVer to origin"
        } else {
            Write-Warning "git push origin main failed; run 'git push' manually."
        }
    }
}
