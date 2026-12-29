param(
    [Parameter(Mandatory)][string]$PhpExecutable,
    [ValidatePattern('^[a-f0-9]{32}$')][string]$Recover
)
$ErrorActionPreference = 'Stop'
$project = Split-Path -Parent $PSScriptRoot
$runner = Join-Path $PSScriptRoot 'payroll-backup.php'
$mode = if ($Recover) { "--recover=$Recover" } else { '--work' }
$root = & $PhpExecutable -d variables_order=EGPCS $runner --root
if ($LASTEXITCODE -ne 0 -or !(Test-Path -LiteralPath $root -PathType Container)) { throw 'Private backup storage is not available.' }
$workerArgs = @('-d','variables_order=EGPCS', ('"' + $runner + '"'), $mode)
Start-Process -FilePath $PhpExecutable -ArgumentList $workerArgs -WorkingDirectory $project -WindowStyle Hidden -RedirectStandardOutput (Join-Path $root 'worker.out.log') -RedirectStandardError (Join-Path $root 'worker.error.log')
