Set objShell = CreateObject("WScript.Shell")
objShell.Run "powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File ""c:\Github\EDP-Activity-7\scripts\launch-rootstock.ps1""", 0, False
