param(
    [string]$PhpExecutable,
    [string]$MysqlBin,
    [switch]$RegisterTask,
    [switch]$RunNow
)
$ErrorActionPreference = 'Stop'
$project = (Resolve-Path -LiteralPath (Split-Path -Parent $PSScriptRoot)).Path
$laragon = Split-Path -Parent (Split-Path -Parent $project)
$runner = Join-Path $PSScriptRoot 'payroll-backup.php'
if ($RunNow -and !$RegisterTask) { throw '-RunNow requires -RegisterTask.' }
if (!$PhpExecutable) {
    $available = @(Get-ChildItem -Path (Join-Path $laragon 'bin/php/*/php.exe'))
    if ($available.Count -ne 1) { throw 'Provide -PhpExecutable for this Laragon installation.' }
    $PhpExecutable = $available[0].FullName
}
if (!$MysqlBin) {
    $started = @(Get-Process mysqld -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Path -Unique | Where-Object { $_ })
    if ($started.Count -eq 1) { $MysqlBin = Split-Path -Parent $started[0] }
    else {
        $available = @(Get-ChildItem -Path (Join-Path $laragon 'bin/mysql/*/bin/mysqld.exe'))
        if ($available.Count -ne 1) { throw 'Provide -MysqlBin for this Laragon installation.' }
        $MysqlBin = Split-Path -Parent $available[0].FullName
    }
}
$PhpExecutable = (Resolve-Path -LiteralPath $PhpExecutable).Path
$MysqlBin = (Resolve-Path -LiteralPath $MysqlBin).Path
$root = & $PhpExecutable -d variables_order=EGPCS $runner --root
if ($LASTEXITCODE -ne 0 -or !$root) { throw 'Cannot determine the private backup directory.' }
$root = [IO.Path]::GetFullPath($root).TrimEnd('\')
$www = (Split-Path -Parent $project).TrimEnd('\')
if ($root -eq $www -or $root.StartsWith($www + '\', [StringComparison]::OrdinalIgnoreCase)) {
    throw 'Backup storage must be outside the web directory.'
}
for ($path = $root; $path; $path = Split-Path -Parent $path) {
    $item = Get-Item -LiteralPath $path -Force -ErrorAction SilentlyContinue
    if ($item -and ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw "Directory is a reparse point: $path" }
}
if (!(Test-Path -LiteralPath $root)) { New-Item -Path $root -ItemType Directory | Out-Null }
$current = [Security.Principal.WindowsIdentity]::GetCurrent()
$acl = Get-Acl -LiteralPath $root
$ownerSid = $acl.GetOwner([Security.Principal.SecurityIdentifier])
if ($ownerSid.Value -ne $current.User.Value -and $ownerSid.Value -ne 'S-1-5-32-544') { throw 'Backup storage belongs to another Windows user.' }
$acl.SetAccessRuleProtection($true, $false)
foreach ($rule in @($acl.Access)) { $acl.RemoveAccessRuleAll($rule) }
foreach ($sid in @($current.User.Value, 'S-1-5-18', 'S-1-5-32-544') | Select-Object -Unique) {
    $identity = [Security.Principal.SecurityIdentifier]::new($sid)
    $rule = [Security.AccessControl.FileSystemAccessRule]::new($identity, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')
    $acl.AddAccessRule($rule)
}
Set-Acl -LiteralPath $root -AclObject $acl
$oldMysql = $env:PAYROLL_BACKUP_MYSQL_BIN
try {
    $env:PAYROLL_BACKUP_MYSQL_BIN = $MysqlBin
    & $PhpExecutable -d variables_order=EGPCS $runner --setup
    if ($LASTEXITCODE -ne 0) { throw 'Backup storage preparation failed.' }
} finally {
    $env:PAYROLL_BACKUP_MYSQL_BIN = $oldMysql
}
if (!$RegisterTask) { return }

$config = Get-Content -Raw -LiteralPath (Join-Path $root 'config.json') | ConvertFrom-Json
if ($config.php -ne $PhpExecutable -or $config.mysql -ne $MysqlBin) { throw 'The PHP or MySQL executable differs from the configured installation.' }
$taskName = 'Mutiara Hikmah Payroll Backup'
$arguments = '-d variables_order=EGPCS "' + $runner + '" --tick'
$existing = Get-ScheduledTask -TaskName $taskName -TaskPath '\' -ErrorAction SilentlyContinue
if ($existing) {
    $existingOwner = $existing.Principal.UserId
    if ($existingOwner -notmatch '^S-1-') {
        $existingOwner = ([Security.Principal.NTAccount]::new($existingOwner)).Translate([Security.Principal.SecurityIdentifier]).Value
    }
    if ($existing.Actions.Count -ne 1 -or $existingOwner -ne $current.User.Value -or $existing.Principal.LogonType -ne 'S4U' -or
        $existing.Actions[0].Execute -ne $PhpExecutable -or $existing.Actions[0].Arguments -ne $arguments -or $config.php -ne $PhpExecutable) {
        throw 'The existing task belongs to a different installation or Windows account.'
    }
} else {
    $escape = { param($value) [Security.SecurityElement]::Escape([string]$value) }
    $start = [DateTimeOffset]::Now.AddMinutes(1).ToString('yyyy-MM-ddTHH:mm:sszzz')
    $xml = @"
<?xml version="1.0" encoding="UTF-16"?>
<Task version="1.4" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
 <RegistrationInfo><Description>Cadangan database Penggajian Mutiara Hikmah</Description></RegistrationInfo>
 <Triggers>
  <TimeTrigger><Repetition><Interval>PT1M</Interval><StopAtDurationEnd>false</StopAtDurationEnd></Repetition><StartBoundary>$start</StartBoundary><Enabled>true</Enabled></TimeTrigger>
  <BootTrigger><Enabled>true</Enabled><Delay>PT1M</Delay></BootTrigger>
 </Triggers>
 <Principals><Principal id="Owner"><UserId>$($current.User.Value)</UserId><LogonType>S4U</LogonType><RunLevel>LeastPrivilege</RunLevel></Principal></Principals>
 <Settings><MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy><DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries><StopIfGoingOnBatteries>false</StopIfGoingOnBatteries><StartWhenAvailable>true</StartWhenAvailable><ExecutionTimeLimit>PT6H</ExecutionTimeLimit><Enabled>true</Enabled></Settings>
 <Actions Context="Owner"><Exec><Command>$(& $escape $PhpExecutable)</Command><Arguments>$(& $escape $arguments)</Arguments><WorkingDirectory>$(& $escape $project)</WorkingDirectory></Exec></Actions>
</Task>
"@
    try {
        Register-ScheduledTask -TaskName $taskName -TaskPath '\' -Xml $xml | Out-Null
    } catch {
        throw "Pendaftaran task Windows gagal. Jika Access is denied, jalankan PowerShell sebagai Administrator dengan akun Windows yang sama. $($_.Exception.Message)"
    }
}
if ($RunNow) { Start-ScheduledTask -TaskName $taskName -TaskPath '\' }
Write-Output "Task terdaftar: $taskName. Periksa hasil pada Riwayat Backup."
