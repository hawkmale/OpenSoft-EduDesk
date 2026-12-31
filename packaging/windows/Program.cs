using System.Diagnostics;
using System.Net.Http;
using System.Net.Sockets;
using System.Text;
using System.Windows.Forms;

namespace OpenSoftEduDeskLauncher;

internal static class Program
{
    [STAThread]
    private static void Main()
    {
        ApplicationConfiguration.Initialize();
        Application.Run(new LauncherForm());
    }
}

internal sealed class LauncherForm : Form
{
    private const int Port = 8787;
    private readonly string _root = Path.Combine(AppContext.BaseDirectory, "app");
    private readonly string _php = Path.Combine(AppContext.BaseDirectory, "runtime", "php", "php.exe");
    private readonly Label _status = new() { AutoSize = true, Text = "Preparing local application..." };
    private readonly Button _open = new() { Text = "Open EduDesk", Enabled = false, Width = 130 };
    private readonly Button _stop = new() { Text = "Stop server and exit", Enabled = false, Width = 160 };
    private readonly Button _logs = new() { Text = "Open logs", Width = 100 };
    private Process? _server;
    private bool _freshDatabase;
    private bool _closing;

    public LauncherForm()
    {
        Text = "OpenSoft EduDesk";
        Width = 520;
        Height = 190;
        FormBorderStyle = FormBorderStyle.FixedDialog;
        MaximizeBox = false;
        StartPosition = FormStartPosition.CenterScreen;

        var heading = new Label
        {
            Text = "OpenSoft EduDesk · Local Windows Preview",
            AutoSize = true,
            Font = new Font(Font.FontFamily, 12, FontStyle.Bold),
            Left = 20,
            Top = 20
        };
        _status.Left = 20;
        _status.Top = 65;
        _open.Left = 20;
        _open.Top = 105;
        _stop.Left = 165;
        _stop.Top = 105;
        _logs.Left = 340;
        _logs.Top = 105;
        Controls.AddRange([heading, _status, _open, _stop, _logs]);

        _open.Click += (_, _) => OpenBrowser();
        _stop.Click += (_, _) => Close();
        _logs.Click += (_, _) => OpenLogs();
        Shown += async (_, _) => await StartApplicationAsync();
        FormClosing += (_, _) => StopServer();
    }

    private async Task StartApplicationAsync()
    {
        try
        {
            if (!Directory.Exists(_root) || !File.Exists(_php))
                throw new FileNotFoundException("The installed application or bundled PHP runtime is missing.");

            Directory.CreateDirectory(Path.Combine(_root, "storage", "logs"));
            Directory.CreateDirectory(Path.Combine(_root, "storage", "framework", "cache", "data"));
            Directory.CreateDirectory(Path.Combine(_root, "storage", "framework", "sessions"));
            Directory.CreateDirectory(Path.Combine(_root, "storage", "framework", "views"));
            Directory.CreateDirectory(Path.Combine(_root, "bootstrap", "cache"));
            Directory.CreateDirectory(Path.Combine(_root, "database"));

            await Task.Run(InitializeEnvironment);
            SetStatus("Applying database updates...");
            await RunArtisanAsync("migrate", "--force");
            if (_freshDatabase)
                await RunArtisanAsync("db:seed", "--class=WindowsPreviewSeeder", "--force");

            SetStatus("Starting local web server...");
            var start = new ProcessStartInfo
            {
                FileName = _php,
                WorkingDirectory = _root,
                UseShellExecute = false,
                CreateNoWindow = true,
                RedirectStandardOutput = true,
                RedirectStandardError = true
            };
            start.ArgumentList.Add("artisan");
            start.ArgumentList.Add("serve");
            start.ArgumentList.Add("--host=127.0.0.1");
            start.ArgumentList.Add($"--port={Port}");
            start.Environment["APP_URL"] = $"http://127.0.0.1:{Port}";
            start.Environment["APP_ENV"] = "production";
            start.Environment["APP_DEBUG"] = "false";

            _server = new Process { StartInfo = start, EnableRaisingEvents = true };
            _server.OutputDataReceived += (_, e) => AppendLog(e.Data);
            _server.ErrorDataReceived += (_, e) => AppendLog(e.Data);
            _server.Exited += (_, _) => { if (!_closing) SetStatus("The local server stopped. Check the logs."); };
            if (!_server.Start())
                throw new InvalidOperationException("Could not start the PHP web server.");
            _server.BeginOutputReadLine();
            _server.BeginErrorReadLine();

            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(2) };
            var ready = false;
            for (var i = 0; i < 60; i++)
            {
                if (_server.HasExited)
                    throw new InvalidOperationException("The PHP web server exited. Check storage/logs/laravel.log.");
                try
                {
                    using var response = await http.GetAsync($"http://127.0.0.1:{Port}/up");
                    if (response.IsSuccessStatusCode) { ready = true; break; }
                }
                catch { /* The local server is still starting. */ }
                await Task.Delay(500);
            }

            if (!ready)
                throw new TimeoutException("The local web server did not become ready within 30 seconds.");

            SetStatus($"EduDesk is running at http://127.0.0.1:{Port}");
            _open.Enabled = true;
            _stop.Enabled = true;
            OpenBrowser();
        }
        catch (Exception ex)
        {
            AppendLog(ex.ToString());
            SetStatus("Startup failed. Click Open logs for details.");
            MessageBox.Show(this, ex.Message + Environment.NewLine + Environment.NewLine + "See storage/logs/laravel.log and launcher.log for details.", "OpenSoft EduDesk", MessageBoxButtons.OK, MessageBoxIcon.Error);
            _stop.Enabled = true;
        }
    }

    private void InitializeEnvironment()
    {
        var envPath = Path.Combine(_root, ".env");
        var examplePath = Path.Combine(_root, ".env.example");
        if (!File.Exists(envPath))
        {
            if (!File.Exists(examplePath))
                throw new FileNotFoundException("The .env.example configuration file is missing.");
            File.Copy(examplePath, envPath);
        }

        var lines = File.ReadAllLines(envPath).ToList();
        SetEnv(lines, "APP_NAME", "\"OpenSoft EduDesk\"");
        SetEnv(lines, "APP_ENV", "production");
        SetEnv(lines, "APP_DEBUG", "false");
        SetEnv(lines, "APP_URL", $"http://127.0.0.1:{Port}");
        SetEnv(lines, "DB_CONNECTION", "sqlite");
        SetEnv(lines, "DB_DATABASE", "database/database.sqlite");
        SetEnv(lines, "SESSION_DRIVER", "file");
        SetEnv(lines, "CACHE_STORE", "file");
        SetEnv(lines, "QUEUE_CONNECTION", "sync");
        SetEnv(lines, "MAIL_MAILER", "log");
        File.WriteAllLines(envPath, lines, new UTF8Encoding(false));

        var databasePath = Path.Combine(_root, "database", "database.sqlite");
        var freshDatabase = !File.Exists(databasePath) || new FileInfo(databasePath).Length == 0;
        if (!File.Exists(databasePath))
            File.Create(databasePath).Dispose();

        var key = lines.FirstOrDefault(line => line.StartsWith("APP_KEY=", StringComparison.Ordinal));
        if (key is null || key.Length <= "APP_KEY=".Length)
            RunArtisanSync("key:generate", "--force");

        _freshDatabase = freshDatabase;
    }

    private static void SetEnv(List<string> lines, string name, string value)
    {
        var prefix = name + "=";
        var index = lines.FindIndex(line => line.StartsWith(prefix, StringComparison.Ordinal));
        if (index >= 0) lines[index] = prefix + value;
        else lines.Add(prefix + value);
    }

    private void RunArtisanSync(params string[] args)
    {
        var info = CreateArtisanInfo(args);
        using var process = Process.Start(info) ?? throw new InvalidOperationException("Could not run artisan command.");
        var stdoutTask = process.StandardOutput.ReadToEndAsync();
        var stderrTask = process.StandardError.ReadToEndAsync();
        process.WaitForExit();
        AppendLog(stdoutTask.GetAwaiter().GetResult());
        AppendLog(stderrTask.GetAwaiter().GetResult());
        if (process.ExitCode != 0)
            throw new InvalidOperationException($"Artisan {string.Join(' ', args)} failed with exit code {process.ExitCode}.");
    }

    private async Task RunArtisanAsync(params string[] args)
    {
        await Task.Run(() => RunArtisanSync(args));
    }

    private ProcessStartInfo CreateArtisanInfo(IEnumerable<string> args)
    {
        var info = new ProcessStartInfo
        {
            FileName = _php,
            WorkingDirectory = _root,
            UseShellExecute = false,
            CreateNoWindow = true,
            RedirectStandardOutput = true,
            RedirectStandardError = true
        };
        info.ArgumentList.Add("artisan");
        foreach (var arg in args) info.ArgumentList.Add(arg);
        info.Environment["APP_ENV"] = "production";
        info.Environment["APP_DEBUG"] = "false";
        info.Environment["APP_URL"] = $"http://127.0.0.1:{Port}";
        return info;
    }

    private void OpenBrowser()
    {
        try { Process.Start(new ProcessStartInfo($"http://127.0.0.1:{Port}/admin/login") { UseShellExecute = true }); }
        catch (Exception ex) { AppendLog(ex.ToString()); }
    }

    private void OpenLogs()
    {
        var log = Path.Combine(_root, "storage", "logs");
        Directory.CreateDirectory(log);
        Process.Start(new ProcessStartInfo("explorer.exe", log) { UseShellExecute = true });
    }

    private void SetStatus(string value)
    {
        if (IsDisposed) return;
        if (InvokeRequired) BeginInvoke(new Action(() => _status.Text = value));
        else _status.Text = value;
    }

    private void AppendLog(string? value)
    {
        if (string.IsNullOrWhiteSpace(value)) return;
        try
        {
            var path = Path.Combine(_root, "storage", "logs", "launcher.log");
            lock (_root) File.AppendAllText(path, value + Environment.NewLine);
        }
        catch { /* Do not crash the launcher if a log cannot be written. */ }
    }

    private void StopServer()
    {
        _closing = true;
        try
        {
            if (_server is { HasExited: false })
                _server.Kill(entireProcessTree: true);
        }
        catch { /* The server may already have stopped. */ }
        _server?.Dispose();
    }
}
