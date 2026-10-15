' Elite POS launcher — runs launch.bat without a visible console window.
' The desktop shortcut created by the installer points here.
Set fso = CreateObject("Scripting.FileSystemObject")
Set sh  = CreateObject("WScript.Shell")
baseDir = fso.GetParentFolderName(WScript.ScriptFullName)
sh.CurrentDirectory = baseDir
' 0 = hidden window, False = don't wait (the .bat waits on the app itself)
sh.Run """" & baseDir & "\launch.bat""", 0, False
