; TokoKu POS Desktop — Inno Setup 6 Installer Script
; Compile via: iscc /DAppVersion=1.0.0 TokoKuPOS.iss

#ifndef AppVersion
  #define AppVersion "1.0.0"
#endif

#define AppName "TokoKu POS"
#define AppPublisher "TokoKu POS"
#define AppExeWrapper "scripts\Launch-POS.vbs"
#define AppLanWrapper "scripts\Launch-POS-LAN.vbs"

[Setup]
AppId={{8F6D3E12-4A9B-4C71-9E2B-5F0A8D1C2E34}
AppName={#AppName}
AppVersion={#AppVersion}
AppVerName={#AppName} {#AppVersion}
AppPublisher={#AppPublisher}
DefaultDirName={autopf}\{#AppName}
DefaultGroupName={#AppName}
DisableProgramGroupPage=yes
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
PrivilegesRequired=lowest
PrivilegesRequiredOverridesAllowed=dialog
OutputDir=dist
OutputBaseFilename=TokoKu-POS-Setup-v{#AppVersion}-win64
SetupIconFile=assets\tokoku.ico
UninstallDisplayIcon={app}\assets\tokoku.ico
Compression=lzma2/ultra64
SolidCompression=yes
WizardStyle=modern
CloseApplications=yes
RestartApplications=no

[Languages]
Name: "english"; MessagesFile: "compiler:Default.isl"

[Tasks]
Name: "desktopicon"; Description: "Buat ikon shortcut {#AppName} di Desktop"; GroupDescription: "Shortcut:"
Name: "lanicon"; Description: "Buat shortcut Mode Server Multi-Kasir LAN di Desktop"; GroupDescription: "Shortcut:"; Flags: unchecked
Name: "lanfirewall"; Description: "Izinkan akses jaringan lokal (Windows Firewall port 18780) untuk Multi-Kasir LAN"; GroupDescription: "Jaringan Multi-Kasir:"; Flags: unchecked
Name: "startup"; Description: "Jalankan {#AppName} otomatis saat Windows menyala"; GroupDescription: "Opsi Tambahan:"; Flags: unchecked
Name: "printagent"; Description: "Jalankan TokoKu Print Agent (cetak printer USB lokal tanpa sharing)"; GroupDescription: "Opsi Tambahan:"

[Files]
; Entire staged production bundle (php/, app/, scripts/, config/, assets/, Panduan-POS-Desktop.pdf)
Source: "build\stage\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Icons]
Name: "{group}\{#AppName}"; Filename: "wscript.exe"; Parameters: """{app}\{#AppExeWrapper}"""; WorkingDir: "{app}"; IconFilename: "{app}\assets\tokoku.ico"
Name: "{group}\{#AppName} (Server LAN)"; Filename: "wscript.exe"; Parameters: """{app}\{#AppLanWrapper}"""; WorkingDir: "{app}"; IconFilename: "{app}\assets\tokoku.ico"
Name: "{group}\Buka Firewall Multi-Kasir LAN"; Filename: "{app}\Buka-Firewall-LAN.bat"; WorkingDir: "{app}"
Name: "{group}\Hubungkan PC Kasir Client (LAN)"; Filename: "{app}\Hubungkan-Kasir-Client.bat"; WorkingDir: "{app}"
Name: "{group}\TokoKu Print Agent (USB Lokal)"; Filename: "wscript.exe"; Parameters: """{app}\scripts\Launch-Print-Agent.vbs"""; WorkingDir: "{app}"; IconFilename: "{app}\assets\tokoku.ico"
Name: "{group}\Panduan Penggunaan (PDF)"; Filename: "{app}\Panduan-POS-Desktop.pdf"
Name: "{group}\Uninstall {#AppName}"; Filename: "{uninstallexe}"

Name: "{autodesktop}\{#AppName}"; Filename: "wscript.exe"; Parameters: """{app}\{#AppExeWrapper}"""; WorkingDir: "{app}"; IconFilename: "{app}\assets\tokoku.ico"; Tasks: desktopicon
Name: "{autodesktop}\{#AppName} (Server LAN)"; Filename: "wscript.exe"; Parameters: """{app}\{#AppLanWrapper}"""; WorkingDir: "{app}"; IconFilename: "{app}\assets\tokoku.ico"; Tasks: lanicon
Name: "{userstartup}\{#AppName}"; Filename: "wscript.exe"; Parameters: """{app}\{#AppExeWrapper}"""; WorkingDir: "{app}"; IconFilename: "{app}\assets\tokoku.ico"; Tasks: startup
Name: "{userstartup}\TokoKu Print Agent"; Filename: "wscript.exe"; Parameters: """{app}\scripts\Launch-Print-Agent.vbs"""; WorkingDir: "{app}"; IconFilename: "{app}\assets\tokoku.ico"; Tasks: printagent

[Run]
Filename: "netsh"; Parameters: "advfirewall firewall add rule name=""TokoKu POS LAN (Port 18780)"" dir=in action=allow protocol=TCP localport=18780 profile=private"; Flags: runhidden; Tasks: lanfirewall
Filename: "wscript.exe"; Parameters: """{app}\scripts\Launch-Print-Agent.vbs"""; Flags: nowait runhidden; Tasks: printagent
Filename: "wscript.exe"; Parameters: """{app}\{#AppExeWrapper}"""; Description: "Jalankan {#AppName} sekarang"; Flags: nowait postinstall skipifsilent

[UninstallRun]
Filename: "taskkill"; Parameters: "/F /IM php.exe"; Flags: runhidden; RunOnceId: "StopPhpServer"
Filename: "netsh"; Parameters: "advfirewall firewall delete rule name=""TokoKu POS LAN (Port 18780)"""; Flags: runhidden; RunOnceId: "RemoveFirewallRule"

[Code]
procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
begin
  if CurUninstallStep = usPostUninstall then
  begin
    MsgBox('TokoKu POS berhasil dicopot.' + #13#10 + #13#10 +
           'Data toko & backup database Anda tetap aman tersimpan di:' + #13#10 +
           ExpandConstant('{localappdata}\TokoKuPOS'),
           mbInformation, MB_OK);
  end;
end;
