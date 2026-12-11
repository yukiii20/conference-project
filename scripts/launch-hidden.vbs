' Runs a PowerShell script from this folder with no visible window, waits for it and returns its exit
' code, so Task Scheduler sees a failure and applies the task's restart settings.
'   wscript.exe launch-hidden.vbs                      -> cms-monitor.ps1 (task ConferenceCMS-XamppMonitor)
'   wscript.exe launch-hidden.vbs live-autostart.ps1   -> live-autostart.ps1 (task ConferenceCMS-DockerLive)
'   wscript.exe launch-hidden.vbs live-backup-task.ps1 -> live-backup-task.ps1 (task ConferenceCMS-LiveBackup)
Option Explicit
Dim shell, fso, scriptDir, target, cmd, rc
Set shell = CreateObject("WScript.Shell")
Set fso = CreateObject("Scripting.FileSystemObject")
scriptDir = fso.GetParentFolderName(WScript.ScriptFullName)

target = "cms-monitor.ps1"
If WScript.Arguments.Count > 0 Then target = WScript.Arguments(0)
' Only a plain .ps1 file name from this folder, so the launcher runs nothing but the project's own scripts.
If InStr(target, "\") > 0 Or InStr(target, "/") > 0 Or LCase(Right(target, 4)) <> ".ps1" Then WScript.Quit 2
If Not fso.FileExists(scriptDir & "\" & target) Then WScript.Quit 2

cmd = "powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File """ & _
      scriptDir & "\" & target & """"
rc = shell.Run(cmd, 0, True)
WScript.Quit rc
