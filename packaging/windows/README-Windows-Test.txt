OpenSoft EduDesk — Windows Preview 0.1.0
===========================================

This is an early local preview build for installation and workflow testing.
It is NOT a production-ready release.

Install
-------
1. Run OpenSoft-EduDesk-Setup.exe.
2. Keep the default per-user install location, or choose another writable folder.
3. Leave "Launch OpenSoft EduDesk" checked at the end.
4. The launcher starts a local PHP server and opens the login page in your browser.

First login
-----------
Username: admin@academico.test
Password: secret

Change the password after the first login. This is a shared demo credential.

Local-only operation
--------------------
- The application binds to 127.0.0.1:8787 and is not intended to be exposed to a LAN or the public internet.
- The application, PHP runtime and SQLite database are installed locally.
- No Docker Desktop, external database server or cloud account is required.
- The initial database contains only the built-in demo administrator and default institution setup. Use fictitious student information only.

Stop
----
Close the OpenSoft EduDesk launcher window or click "Stop server and exit".
The PHP server process is stopped with the launcher.

Data and backup
---------------
The SQLite database is stored at:
  <installation folder>\app\database\database.sqlite

Application logs:
  <installation folder>\app\storage\logs

Uninstalling may remove application files. Back up database.sqlite before uninstalling or reinstalling.

Preview limitations
-------------------
- This is a local web application opened in your browser, not a native Electron application.
- This preview has not been security-reviewed or validated for real school/student data.
- Payment processing, WeChat integrations, cloud synchronization and multi-computer access are not included.
- The initial seed account uses a common demo password; change it immediately.
- Some features may still require further SQLite compatibility and Windows-specific validation.
