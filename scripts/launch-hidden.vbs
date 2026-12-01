' Runs scripts\cms-monitor.ps1 with no visible window (used by the scheduled task
' ConferenceCMS-XamppMonitor). Waits for the monitor and returns its exit code, so Task Scheduler
' sees a failure and applies the task's restart settings.
Option Explicit
Dim shell, fso, scriptDir, cmd, rc
Set shell = CreateObject("WScript.Shell")
Set fso = CreateObject("Scripting.FileSystemObject")
scriptDir = fso.GetParentFolderName(WScript.ScriptFullName)

cmd = "powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File """ & _
      scriptDir & "\cms-monitor.ps1"""
rc = shell.Run(cmd, 0, True)
WScript.Quit rc
