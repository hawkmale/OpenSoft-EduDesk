#define MyAppName "OpenSoft EduDesk"
#define MyAppVersion "0.1.0-preview"
#define MyAppPublisher "OpenSoft"
#define MyAppExeName "OpenSoft-EduDesk.exe"

[Setup]
AppId={{C6A7A54D-73D7-47B9-9AB5-ED0DE5000001}
AppName={#MyAppName}
AppVersion={#MyAppVersion}
AppPublisher={#MyAppPublisher}
DefaultDirName={localappdata}\Programs\OpenSoftEduDesk
DefaultGroupName={#MyAppName}
DisableProgramGroupPage=yes
PrivilegesRequired=lowest
ArchitecturesAllowed=x64
ArchitecturesInstallIn64BitMode=x64
OutputDir=..\..\dist\installer
OutputBaseFilename=OpenSoft-EduDesk-Setup
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
UninstallDisplayIcon={app}\OpenSoft-EduDesk.exe
CloseApplications=yes
RestartApplications=no

[Languages]
Name: "english"; MessagesFile: "compiler:Default.isl"

[Tasks]
Name: "desktopicon"; Description: "Create a desktop shortcut"; GroupDescription: "Additional shortcuts:"; Flags: unchecked

[Files]
Source: "..\..\dist\app\*"; DestDir: "{app}\app"; Excludes: ".env,database\database.sqlite,storage\logs\*,bootstrap\cache\*.php"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "..\..\dist\app\.env"; DestDir: "{app}\app"; Flags: onlyifdoesntexist uninsneveruninstall
Source: "..\..\dist\app\database\database.sqlite"; DestDir: "{app}\app\database"; Flags: onlyifdoesntexist uninsneveruninstall
Source: "..\..\dist\php\*"; DestDir: "{app}\runtime\php"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "..\..\dist\OpenSoft-EduDesk.exe"; DestDir: "{app}"; Flags: ignoreversion
Source: "README-Windows-Test.txt"; DestDir: "{app}"; Flags: ignoreversion

[Icons]
Name: "{autoprograms}\{#MyAppName}"; Filename: "{app}\{#MyAppExeName}"
Name: "{autodesktop}\{#MyAppName}"; Filename: "{app}\{#MyAppExeName}"; Tasks: desktopicon

[Run]
Filename: "{app}\{#MyAppExeName}"; Description: "Launch OpenSoft EduDesk"; Flags: postinstall nowait skipifsilent
