; ============================================================================
; Elite POS — Inno Setup installer script
; Produces: dist\Elite-POS-Setup.exe
; Source  : dist\ElitePOS  (the folder assembled by build.ps1)
;
; Installs PER-USER into %LOCALAPPDATA%\Programs\ElitePOS so the app folder
; (incl. Laravel's storage/ and the DB) stays writable without admin rights.
; ============================================================================

; These can be overridden per-site by build-site.ps1 via  iscc /DName=value
#ifndef AppName
  #define AppName      "Elite POS"
#endif
#define AppVersion   "1.0.0"
#define AppPublisher "Techsols"
#ifndef SourceDir
  #define SourceDir    "build\dist\ElitePOS"
#endif
#ifndef OutputDir
  #define OutputDir    "build\dist"
#endif
#ifndef OutputBaseFilename
  #define OutputBaseFilename "Elite-POS-Setup"
#endif
#ifndef InstallDirName
  #define InstallDirName "ElitePOS"
#endif
; Per-site license gate (online verify at install). build-site.ps1 bakes these in via /D:
;   RequireKey=1 turns the gate on; CloudUrl + SiteToken let the installer call the cloud.
#ifndef RequireKey
  #define RequireKey "0"
#endif
#ifndef CloudUrl
  #define CloudUrl ""
#endif
#ifndef SiteToken
  #define SiteToken ""
#endif
; Per-site web-server port (build-site.ps1 bakes it into settings.json + .env and passes it here
; so the LAN firewall rule opens THIS site's port, not a hard-coded 8899).
#ifndef WebPort
  #define WebPort "8899"
#endif

[Setup]
AppName={#AppName}
AppVersion={#AppVersion}
AppPublisher={#AppPublisher}
DefaultDirName={localappdata}\Programs\{#InstallDirName}
DefaultGroupName={#AppName}
UninstallDisplayIcon={app}\www\public\favicon.ico
OutputDir={#OutputDir}
OutputBaseFilename={#OutputBaseFilename}
; Solid lzma2 (max ratio) is correct here: the payload is thousands of small vendor files,
; for which a shared solid dictionary compresses FAR better than per-file blocks. This
; installer (the Engine) is built ONCE, so a ~14 min compile is amortised across every site
; — per-site builds ship only a tiny data pack (datapack.iss), not this.
Compression=lzma2
SolidCompression=yes
ArchitecturesInstallIn64BitMode=x64compatible
PrivilegesRequired=lowest
DisableProgramGroupPage=yes
WizardStyle=modern
; Updating the Engine replaces files (chrome_elf.dll, mysqld.exe, …) that the running app
; holds locked. Inno's own CloseApplications can't cleanly stop the multi-process CEF app or
; the background mysqld, which caused "DeleteFile failed; Access is denied". Instead we hard
; close them ourselves in PrepareToInstall (see [Code]) and tell Inno not to try.
CloseApplications=no
RestartApplications=no

[Files]
Source: "{#SourceDir}\*"; DestDir: "{app}"; Flags: recursesubdirs createallsubdirs ignoreversion

[Registry]
; Record where this install landed. Keyed per-install-dir so several single-site apps
; (ElitePOS-trader, ElitePOS-trader2, …) can coexist on one PC without clobbering each
; other's key. Per-user hive (install is per-user, no admin).
Root: HKCU; Subkey: "Software\{#InstallDirName}"; ValueType: string; ValueName: "InstallDir"; ValueData: "{app}"; Flags: uninsdeletekey

[Icons]
; Shortcuts run launch.vbs via wscript so no console window flashes. Named per-site
; ({#AppName}) so trader / trader2 / … each get their own distinct shortcut.
Name: "{group}\{#AppName}";        Filename: "{sys}\wscript.exe"; Parameters: """{app}\launch.vbs"""; IconFilename: "{app}\www\public\favicon.ico"
Name: "{autodesktop}\{#AppName}";  Filename: "{sys}\wscript.exe"; Parameters: """{app}\launch.vbs"""; IconFilename: "{app}\www\public\favicon.ico"
Name: "{group}\Uninstall {#AppName}"; Filename: "{uninstallexe}"

[Run]
Filename: "{sys}\wscript.exe"; Parameters: """{app}\launch.vbs"""; Description: "Launch {#AppName} now"; Flags: postinstall nowait skipifsilent

[UninstallDelete]
; Leave the user's live DB in %APPDATA%\{#InstallDirName} by default (their sales data!).
; Uncomment the next line only if you want uninstall to also wipe the local data.
; Type: filesandordirs; Name: "{userappdata}\{#InstallDirName}"

[Code]
var
  KeyPage: TInputQueryWizardPage;

{ ---- Per-site license gate (online verify at install) ---------------------------------------
  The key check reuses the app's exact activation logic: a lightweight PRECHECK here (before any
  files are copied) blocks a bad key or an offline machine up front; the real device binding +
  license.json is written AFTER copy by the bundled php (license:activate), so the install is
  pre-activated and then runs fully offline. One key = one computer is enforced by the cloud
  (a key already bound to a different machine is rejected). RequireKey/CloudUrl/SiteToken are
  baked per-site by build-site.ps1. }

{ POST the key to the cloud precheck. Returns True if the cloud was REACHED (online); OutStatus holds
  the parsed status (unused/active/blocked/invalid/not_required/error). }
function CloudPrecheck(Key: String; var OutStatus: String): Boolean;
var
  Http: Variant;
  Resp: String;
  p, q: Integer;
begin
  Result := False;
  OutStatus := 'offline';
  try
    Http := CreateOleObject('WinHttp.WinHttpRequest.5.1');
    Http.Open('POST', '{#CloudUrl}/api/license/precheck', False);
    Http.SetRequestHeader('Content-Type', 'application/json');
    Http.SetRequestHeader('Accept', 'application/json');
    Http.SetRequestHeader('Authorization', 'Bearer {#SiteToken}');
    Http.Send('{"key":"' + Key + '"}');
    Resp := Http.ResponseText;
    Result := True;           { got an HTTP response => the machine is online }
    OutStatus := 'error';
    p := Pos('"status":"', Resp);
    if p > 0 then begin
      Resp := Copy(Resp, p + Length('"status":"'), 200);
      q := Pos('"', Resp);
      if q > 0 then OutStatus := Copy(Resp, 1, q - 1);
    end;
  except
    Result := False;          { connection failed => offline }
    OutStatus := 'offline';
  end;
end;

procedure InitializeWizard;
begin
  if '{#RequireKey}' = '1' then begin
    KeyPage := CreateInputQueryPage(wpWelcome,
      'License activation',
      'Enter the activation key for this computer',
      'This copy of Techsols POS must be activated online. Enter the key your administrator gave you for THIS computer. An internet connection is required, and each computer needs its own key.');
    KeyPage.Add('Activation key:', False);
    { allow pre-filling / scripted-silent installs: setup.exe /KEY=ABCD-EFGH-JKLM-NPQR }
    KeyPage.Values[0] := ExpandConstant('{param:KEY|}');
  end;
end;

{ The key to activate with: the wizard field for an interactive install, or the /KEY= command-line
  parameter for a silent (scripted / MDM) install. }
function GatheredKey: String;
begin
  if WizardSilent then
    Result := Uppercase(Trim(ExpandConstant('{param:KEY|}')))
  else if KeyPage <> nil then
    Result := Uppercase(Trim(KeyPage.Values[0]))
  else
    Result := '';
end;

{ Block leaving the key page unless the cloud confirms the key (online) is valid + not blocked. }
function NextButtonClick(CurPageID: Integer): Boolean;
var
  Key, St: String;
  Online: Boolean;
begin
  Result := True;
  if ('{#RequireKey}' = '1') and (KeyPage <> nil) and (CurPageID = KeyPage.ID) then begin
    Key := Uppercase(Trim(KeyPage.Values[0]));
    if Key = '' then begin
      MsgBox('Please enter your activation key.', mbError, MB_OK);
      Result := False; Exit;
    end;
    WizardForm.NextButton.Enabled := False;
    Online := CloudPrecheck(Key, St);
    WizardForm.NextButton.Enabled := True;
    if not Online then begin
      MsgBox('This computer must be ONLINE to activate the license. Please connect to the internet and try again.', mbError, MB_OK);
      Result := False; Exit;
    end;
    if St = 'invalid' then begin
      MsgBox('That activation key is not valid for this site. Please check it with your administrator.', mbError, MB_OK);
      Result := False; Exit;
    end;
    if St = 'blocked' then begin
      MsgBox('That activation key has been blocked. Please contact your administrator.', mbError, MB_OK);
      Result := False; Exit;
    end;
    if St = 'error' then begin
      MsgBox('Could not verify the activation key right now. Please try again in a moment.', mbError, MB_OK);
      Result := False; Exit;
    end;
    { 'unused' / 'active' / 'not_required' -> proceed; this machine is bound after the files copy. }
  end;
end;

{ After files are copied, bind THIS machine via the bundled php (same fingerprint + license.json as
  the in-app flow). On failure (e.g. the key is already in use on another computer), roll the
  install back. The common offline/invalid/blocked cases were already blocked by the precheck. }
procedure CurStepChanged(CurStep: TSetupStep);
var
  RC: Integer;
  Key: String;
begin
  if CurStep = ssPostInstall then begin
    { Phase 3.2 (mobile scanner over Wi-Fi): allow TCP 8899 inbound on the PRIVATE profile only,
      so a phone on the same local network can reach the POS. Elevated via UAC because a per-user
      install has no admin rights; best-effort — if the prompt is declined the install still
      succeeds and the shop can add the rule later. Delete-then-add avoids duplicates on reinstall. }
    ShellExec('runas', ExpandConstant('{cmd}'),
      '/c netsh advfirewall firewall delete rule name="{#AppName} Scanner (LAN)" >nul 2>&1 & ' +
      'netsh advfirewall firewall add rule name="{#AppName} Scanner (LAN)" dir=in action=allow protocol=TCP localport={#WebPort} profile=private',
      '', SW_HIDE, ewWaitUntilTerminated, RC);
  end;
  if (CurStep = ssPostInstall) and ('{#RequireKey}' = '1') then begin
    Key := GatheredKey;
    Exec(ExpandConstant('{app}\php\php.exe'),
         ExpandConstant('{app}\www\artisan') + ' license:activate "' + Key + '"',
         ExpandConstant('{app}\www'), SW_HIDE, ewWaitUntilTerminated, RC);
    if RC <> 0 then begin
      MsgBox('This computer could not be activated with that key (it may already be in use on another computer). Setup will be removed.', mbError, MB_OK);
      { roll back: remove the files + this install''s registry key }
      Exec(ExpandConstant('{cmd}'), '/c rmdir /S /Q "' + ExpandConstant('{app}') + '"', '', SW_HIDE, ewWaitUntilTerminated, RC);
      RegDeleteKeyIncludingSubkeys(HKCU, 'Software\{#InstallDirName}');
      Abort;
    end;
  end;
end;

{ Hard-close the running app + its bundled database so their locked files (chrome_elf.dll,
  mysqld.exe, dlls) can be replaced on an update. Runs right before file extraction. }
function PrepareToInstall(var NeedsRestart: Boolean): String;
var
  RC: Integer;
begin
  { ElitePOS.exe is unique to this app, so a name-based kill is safe. }
  Exec(ExpandConstant('{cmd}'), '/c taskkill /F /T /IM ElitePOS.exe', '', SW_HIDE, ewWaitUntilTerminated, RC);
  { Kill ONLY the bundled mysqld (its .exe path is under this install) — never a separate
    MySQL/XAMPP install the user may also run. }
  Exec('powershell.exe',
    '-NoProfile -Command "Get-Process mysqld -ErrorAction SilentlyContinue | Where-Object { $_.Path -like ''' + ExpandConstant('{app}') + '*'' } | Stop-Process -Force -ErrorAction SilentlyContinue"',
    '', SW_HIDE, ewWaitUntilTerminated, RC);
  Sleep(1500); { give the OS a moment to release the file handles }
  Result := '';
end;
