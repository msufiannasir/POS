; ============================================================================
; Elite POS — DATA PACK installer (tiny, per-site). Built by build-datapack.ps1.
;
; Carries ONLY this site's data seed + .env. Installs INTO an already-installed Engine
; (located via the registry key the Engine wrote), drops the seed + .env under
; {engine}\datapack\, and raises a reseed.flag. The Engine's launch.bat imports the seed
; into the bundled DB on the next launch. A few MB => compiles in seconds.
; ============================================================================

#ifndef Slug
  #define Slug "site"
#endif
#ifndef SourceDir
  #define SourceDir "build\datapack-src"
#endif
#ifndef OutputDir
  #define OutputDir "build"
#endif
#ifndef OutputBaseFilename
  #define OutputBaseFilename "Elite-POS-Data-Setup"
#endif
#ifndef AppName
  #define AppName "Elite POS Data"
#endif

[Setup]
AppName={#AppName}
AppVersion=1.0.0
AppPublisher=Techsols
; Install INTO the Engine's folder, discovered from the registry key the Engine wrote.
DefaultDirName={code:GetEngineDir}
DisableDirPage=yes
DisableProgramGroupPage=yes
OutputDir={#OutputDir}
OutputBaseFilename={#OutputBaseFilename}
; Fast/small compression is fine here — the payload is one SQL file + one .env (a few MB),
; not the thousands of vendor files the Engine carries.
Compression=lzma2/fast
SolidCompression=no
PrivilegesRequired=lowest
ArchitecturesInstallIn64BitMode=x64compatible
WizardStyle=modern
Uninstallable=no
DisableReadyPage=yes
; A data pack only ADDS files under datapack\ — it never updates ElitePOS.exe or mysqld.exe.
; So do NOT try to close the running app/DB (Inno can't cleanly close the CEF app or the
; background mysqld, which produced the "unable to close applications" error). Nothing the
; pack writes is ever locked by the running app, so skipping this is safe.
CloseApplications=no
RestartApplications=no

[Files]
Source: "{#SourceDir}\data-seed.sql"; DestDir: "{app}\datapack"; Flags: ignoreversion
Source: "{#SourceDir}\site.env";      DestDir: "{app}\datapack"; DestName: ".env"; Flags: ignoreversion

[Run]
Filename: "{sys}\wscript.exe"; Parameters: """{app}\launch.vbs"""; Description: "Launch Elite POS now"; Flags: postinstall nowait skipifsilent

[Code]
function GetEngineDir(Param: String): String;
var Dir: String;
begin
  if RegQueryStringValue(HKCU, 'Software\ElitePOS', 'InstallDir', Dir) and (Dir <> '') then
    Result := Dir
  else
    Result := '';
end;

{ Refuse to run if the Engine isn't installed — otherwise there is nowhere to drop the data. }
function InitializeSetup(): Boolean;
var Dir: String;
begin
  if (not RegQueryStringValue(HKCU, 'Software\ElitePOS', 'InstallDir', Dir)) or (Dir = '') then
  begin
    MsgBox('Elite POS is not installed on this PC yet.' + #13#10 +
           'Please install the Elite POS app first, then run this data pack.',
           mbError, MB_OK);
    Result := False;
  end
  else
    Result := True;
end;

{ Raise the reseed flag so launch.bat imports this seed on the next start. }
procedure CurStepChanged(CurStep: TSetupStep);
begin
  if CurStep = ssPostInstall then
    SaveStringToFile(ExpandConstant('{app}\datapack\reseed.flag'), '1', False);
end;
