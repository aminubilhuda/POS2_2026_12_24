<#
.SYNOPSIS
    TokoKu Print Agent — Jembatan Cetak USB Raw ESC/POS Lokal (Tanpa Printer Sharing)
.DESCRIPTION
    Berjalan ringan di System Tray PC Kasir (127.0.0.1:18789) tanpa memerlukan hak Admin,
    tanpa PHP, dan tanpa Windows Printer Sharing. Mendeteksi semua printer USB lokal pada
    PC Kasir tersebut dan mengirim byte ESC/POS langsung melalui Windows WinSpool RAW API
    (mendukung logo bitmap, auto-cut, dan buka laci uang RJ11).
#>
param(
    [int]$Port = 18789
)

$ErrorActionPreference = 'Stop'

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

$ScriptDir  = Split-Path -Parent $MyInvocation.MyCommand.Path
$InstallDir = Split-Path -Parent $ScriptDir
$IconPath   = Join-Path $InstallDir 'assets\tokoku.ico'

# Single-instance mutex
$mutexCreated = $false
$mutex = New-Object System.Threading.Mutex($true, 'Global\TokoKuPrintAgentInstance', [ref]$mutexCreated)
if (-not $mutexCreated) {
    exit 0
}

# Native C# WinSpool RAW Printer + Loopback HTTP/1.1 Server (zero Admin/URLACL required)
$csharpCode = @'
using System;
using System.Collections.Generic;
using System.Drawing.Printing;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;

namespace TokoKuPrintAgent
{
    public static class RawPrinterHelper
    {
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Ansi)]
        private class DOCINFOA
        {
            [MarshalAs(UnmanagedType.LPStr)] public string pDocName;
            [MarshalAs(UnmanagedType.LPStr)] public string pOutputFile;
            [MarshalAs(UnmanagedType.LPStr)] public string pDataType;
        }

        [DllImport("winspool.Drv", EntryPoint = "OpenPrinterA", SetLastError = true, CharSet = CharSet.Ansi, ExactSpelling = true)]
        private static extern bool OpenPrinter([MarshalAs(UnmanagedType.LPStr)] string szPrinter, out IntPtr hPrinter, IntPtr pd);

        [DllImport("winspool.Drv", EntryPoint = "ClosePrinter", SetLastError = true, ExactSpelling = true)]
        private static extern bool ClosePrinter(IntPtr hPrinter);

        [DllImport("winspool.Drv", EntryPoint = "StartDocPrinterA", SetLastError = true, CharSet = CharSet.Ansi, ExactSpelling = true)]
        private static extern bool StartDocPrinter(IntPtr hPrinter, int level, [In, MarshalAs(UnmanagedType.LPStruct)] DOCINFOA di);

        [DllImport("winspool.Drv", EntryPoint = "EndDocPrinter", SetLastError = true, ExactSpelling = true)]
        private static extern bool EndDocPrinter(IntPtr hPrinter);

        [DllImport("winspool.Drv", EntryPoint = "StartPagePrinter", SetLastError = true, ExactSpelling = true)]
        private static extern bool StartPagePrinter(IntPtr hPrinter);

        [DllImport("winspool.Drv", EntryPoint = "EndPagePrinter", SetLastError = true, ExactSpelling = true)]
        private static extern bool EndPagePrinter(IntPtr hPrinter);

        [DllImport("winspool.Drv", EntryPoint = "WritePrinter", SetLastError = true, ExactSpelling = true)]
        private static extern bool WritePrinter(IntPtr hPrinter, IntPtr pBytes, int dwCount, out int dwWritten);

        public static List<string> ListPrinters()
        {
            var list = new List<string>();
            foreach (string name in PrinterSettings.InstalledPrinters)
            {
                if (!string.IsNullOrWhiteSpace(name)) list.Add(name);
            }
            list.Sort(StringComparer.OrdinalIgnoreCase);
            return list;
        }

        public static string GetDefaultPrinter()
        {
            try
            {
                var ps = new PrinterSettings();
                return ps.IsValid ? ps.PrinterName : "";
            }
            catch { return ""; }
        }

        public static void SendBytes(string printerName, byte[] data)
        {
            if (string.IsNullOrWhiteSpace(printerName))
            {
                printerName = GetDefaultPrinter();
            }
            if (string.IsNullOrWhiteSpace(printerName))
            {
                throw new InvalidOperationException("Printer USB belum dipilih dan tidak ada printer default di Windows.");
            }

            IntPtr hPrinter;
            if (!OpenPrinter(printerName, out hPrinter, IntPtr.Zero))
            {
                int err = Marshal.GetLastWin32Error();
                throw new InvalidOperationException("Gagal membuka printer \"" + printerName + "\" (Win32 error " + err + "). Pastikan printer USB tersambung dan driver terpasang.");
            }

            var di = new DOCINFOA { pDocName = "TokoKu POS Struk", pDataType = "RAW" };
            IntPtr pUnmanaged = Marshal.AllocCoTaskMem(data.Length);
            try
            {
                Marshal.Copy(data, 0, pUnmanaged, data.Length);
                if (!StartDocPrinter(hPrinter, 1, di))
                {
                    throw new InvalidOperationException("StartDocPrinter gagal pada \"" + printerName + "\".");
                }
                try
                {
                    if (!StartPagePrinter(hPrinter))
                    {
                        throw new InvalidOperationException("StartPagePrinter gagal pada \"" + printerName + "\".");
                    }
                    try
                    {
                        int written;
                        if (!WritePrinter(hPrinter, pUnmanaged, data.Length, out written) || written <= 0)
                        {
                            throw new InvalidOperationException("Gagal mengirim data ke printer \"" + printerName + "\".");
                        }
                    }
                    finally { EndPagePrinter(hPrinter); }
                }
                finally { EndDocPrinter(hPrinter); }
            }
            finally
            {
                Marshal.FreeCoTaskMem(pUnmanaged);
                ClosePrinter(hPrinter);
            }
        }
    }

    public class PrintBridgeServer
    {
        private readonly int _port;
        private TcpListener _listener;
        private Thread _thread;
        private volatile bool _running;

        public PrintBridgeServer(int port)
        {
            _port = port;
        }

        public void Start()
        {
            _listener = new TcpListener(IPAddress.Loopback, _port);
            _listener.Start();
            _running = true;
            _thread = new Thread(ListenLoop) { IsBackground = true };
            _thread.Start();
        }

        public void Stop()
        {
            _running = false;
            try { if (_listener != null) _listener.Stop(); } catch { }
        }

        private void ListenLoop()
        {
            while (_running)
            {
                try
                {
                    var client = _listener.AcceptTcpClient();
                    ThreadPool.QueueUserWorkItem(_ => HandleClient(client));
                }
                catch
                {
                    if (!_running) break;
                }
            }
        }

        private static bool IsAllowedOrigin(string origin)
        {
            if (string.IsNullOrEmpty(origin)) return true;
            try
            {
                var uri = new Uri(origin);
                string host = uri.Host.ToLowerInvariant();
                if (host == "localhost" || host == "127.0.0.1" || host == "::1") return true;
                IPAddress ip;
                if (IPAddress.TryParse(host, out ip))
                {
                    byte[] b = ip.GetAddressBytes();
                    if (b.Length == 4)
                    {
                        if (b[0] == 10) return true;
                        if (b[0] == 192 && b[1] == 168) return true;
                        if (b[0] == 172 && b[1] >= 16 && b[1] <= 31) return true;
                    }
                }
            }
            catch { }
            return false;
        }

        private static string JsonEscape(string s)
        {
            if (s == null) return "";
            return s.Replace("\\", "\\\\").Replace("\"", "\\\"").Replace("\r", "\\r").Replace("\n", "\\n");
        }

        private static string ExtractJsonString(string json, string key)
        {
            if (string.IsNullOrEmpty(json)) return "";
            var m = Regex.Match(json, "\"" + Regex.Escape(key) + "\"\\s*:\\s*\"((?:[^\"\\\\]|\\\\.)*)\"");
            if (!m.Success) return "";
            return Regex.Unescape(m.Groups[1].Value);
        }

        private void HandleClient(TcpClient client)
        {
            using (client)
            {
                client.ReceiveTimeout = 5000;
                client.SendTimeout = 5000;
                try
                {
                    var stream = client.GetStream();
                    var headerBytes = new MemoryStream();
                    var buf = new byte[1];
                    int matched = 0;
                    byte[] sep = new byte[] { 13, 10, 13, 10 };
                    while (headerBytes.Length < 32768)
                    {
                        int n = stream.Read(buf, 0, 1);
                        if (n <= 0) break;
                        headerBytes.WriteByte(buf[0]);
                        matched = (buf[0] == sep[matched]) ? matched + 1 : (buf[0] == 13 ? 1 : 0);
                        if (matched == 4) break;
                    }

                    string headerText = Encoding.UTF8.GetString(headerBytes.ToArray());
                    if (string.IsNullOrWhiteSpace(headerText)) return;

                    string[] lines = headerText.Split(new[] { "\r\n" }, StringSplitOptions.RemoveEmptyEntries);
                    if (lines.Length == 0) return;

                    string[] reqLine = lines[0].Split(' ');
                    string method = reqLine.Length > 0 ? reqLine[0].ToUpperInvariant() : "GET";
                    string path = reqLine.Length > 1 ? reqLine[1].Split('?')[0] : "/";

                    int contentLength = 0;
                    string origin = "";
                    for (int i = 1; i < lines.Length; i++)
                    {
                        int idx = lines[i].IndexOf(':');
                        if (idx <= 0) continue;
                        string k = lines[i].Substring(0, idx).Trim().ToLowerInvariant();
                        string v = lines[i].Substring(idx + 1).Trim();
                        if (k == "content-length") int.TryParse(v, out contentLength);
                        if (k == "origin") origin = v;
                    }

                    if (!IsAllowedOrigin(origin))
                    {
                        WriteJson(stream, 403, "{\"message\":\"Origin tidak diizinkan oleh TokoKu Print Agent.\"}", "");
                        return;
                    }

                    string corsOrigin = string.IsNullOrEmpty(origin) ? "*" : origin;

                    if (method == "OPTIONS")
                    {
                        WriteOptions(stream, corsOrigin);
                        return;
                    }

                    string body = "";
                    if (contentLength > 0 && contentLength <= 4 * 1024 * 1024)
                    {
                        byte[] bodyBuf = new byte[contentLength];
                        int read = 0;
                        while (read < contentLength)
                        {
                            int r = stream.Read(bodyBuf, read, contentLength - read);
                            if (r <= 0) break;
                            read += r;
                        }
                        body = Encoding.UTF8.GetString(bodyBuf, 0, read);
                    }

                    if (method == "GET" && (path == "/" || path == "/health"))
                    {
                        string def = RawPrinterHelper.GetDefaultPrinter();
                        var printers = RawPrinterHelper.ListPrinters();
                        string json = "{\"ok\":true,\"app\":\"TokoKu Print Agent\",\"version\":\"1.0.0\",\"hostname\":\"" +
                            JsonEscape(Environment.MachineName) + "\",\"default_printer\":\"" + JsonEscape(def) +
                            "\",\"printer_count\":" + printers.Count + "}";
                        WriteJson(stream, 200, json, corsOrigin);
                        return;
                    }

                    if (method == "GET" && path == "/printers")
                    {
                        var printers = RawPrinterHelper.ListPrinters();
                        var sb = new StringBuilder();
                        sb.Append("{\"data\":[");
                        for (int i = 0; i < printers.Count; i++)
                        {
                            if (i > 0) sb.Append(",");
                            sb.Append("\"").Append(JsonEscape(printers[i])).Append("\"");
                        }
                        sb.Append("],\"default_printer\":\"").Append(JsonEscape(RawPrinterHelper.GetDefaultPrinter())).Append("\"}");
                        WriteJson(stream, 200, sb.ToString(), corsOrigin);
                        return;
                    }

                    if (method == "POST" && path == "/print")
                    {
                        string printerName = ExtractJsonString(body, "printer_name");
                        string b64 = ExtractJsonString(body, "escpos_base64");
                        if (string.IsNullOrWhiteSpace(b64))
                        {
                            WriteJson(stream, 422, "{\"message\":\"Data escpos_base64 kosong.\"}", corsOrigin);
                            return;
                        }
                        byte[] raw = Convert.FromBase64String(b64);
                        RawPrinterHelper.SendBytes(printerName, raw);
                        WriteJson(stream, 200, "{\"ok\":true,\"message\":\"Struk dikirim ke printer USB lokal.\"}", corsOrigin);
                        return;
                    }

                    if (method == "POST" && path == "/open-drawer")
                    {
                        string printerName = ExtractJsonString(body, "printer_name");
                        byte[] drawerPulse = new byte[] { 0x1B, 0x40, 0x1B, 0x70, 0x00, 0x19, 0xFA };
                        RawPrinterHelper.SendBytes(printerName, drawerPulse);
                        WriteJson(stream, 200, "{\"ok\":true,\"message\":\"Perintah buka laci uang dikirim ke printer USB lokal.\"}", corsOrigin);
                        return;
                    }

                    if (method == "POST" && path == "/test-print")
                    {
                        string printerName = ExtractJsonString(body, "printer_name");
                        var ms = new MemoryStream();
                        ms.Write(new byte[] { 0x1B, 0x40, 0x1B, 0x61, 0x01 }, 0, 5);
                        byte[] txt = Encoding.ASCII.GetBytes("TOKOKU POS PRINT AGENT\nPrinter USB Lokal Terhubung!\nPC: " + Environment.MachineName + "\n" + DateTime.Now.ToString("dd/MM/yyyy HH:mm") + "\n\n\n");
                        ms.Write(txt, 0, txt.Length);
                        ms.Write(new byte[] { 0x1D, 0x56, 0x42, 0x00 }, 0, 4);
                        RawPrinterHelper.SendBytes(printerName, ms.ToArray());
                        WriteJson(stream, 200, "{\"ok\":true,\"message\":\"Tes cetak dikirim ke printer USB lokal.\"}", corsOrigin);
                        return;
                    }

                    WriteJson(stream, 404, "{\"message\":\"Endpoint tidak ditemukan.\"}", corsOrigin);
                }
                catch (Exception ex)
                {
                    try
                    {
                        WriteJson(client.GetStream(), 503, "{\"message\":\"" + JsonEscape(ex.Message) + "\"}", "*");
                    }
                    catch { }
                }
            }
        }

        private static void WriteOptions(NetworkStream stream, string corsOrigin)
        {
            string resp =
                "HTTP/1.1 204 No Content\r\n" +
                "Access-Control-Allow-Origin: " + corsOrigin + "\r\n" +
                "Access-Control-Allow-Methods: GET, POST, OPTIONS\r\n" +
                "Access-Control-Allow-Headers: Content-Type, Accept\r\n" +
                "Access-Control-Allow-Private-Network: true\r\n" +
                "Access-Control-Max-Age: 86400\r\n" +
                "Content-Length: 0\r\n" +
                "Connection: close\r\n\r\n";
            byte[] bytes = Encoding.UTF8.GetBytes(resp);
            stream.Write(bytes, 0, bytes.Length);
        }

        private static void WriteJson(NetworkStream stream, int status, string json, string corsOrigin)
        {
            byte[] payload = Encoding.UTF8.GetBytes(json);
            string statusText = status == 200 ? "OK" : (status == 403 ? "Forbidden" : (status == 404 ? "Not Found" : (status == 422 ? "Unprocessable Entity" : "Service Unavailable")));
            string corsHeader = string.IsNullOrEmpty(corsOrigin) ? "" :
                "Access-Control-Allow-Origin: " + corsOrigin + "\r\n" +
                "Access-Control-Allow-Private-Network: true\r\n";
            string header =
                "HTTP/1.1 " + status + " " + statusText + "\r\n" +
                "Content-Type: application/json; charset=utf-8\r\n" +
                corsHeader +
                "Content-Length: " + payload.Length + "\r\n" +
                "Connection: close\r\n\r\n";
            byte[] headerBytes = Encoding.UTF8.GetBytes(header);
            stream.Write(headerBytes, 0, headerBytes.Length);
            stream.Write(payload, 0, payload.Length);
        }
    }
}
'@

Add-Type -TypeDefinition $csharpCode -ReferencedAssemblies @('System.Drawing')

$server = New-Object TokoKuPrintAgent.PrintBridgeServer($Port)
try {
    $server.Start()
} catch {
    [System.Windows.Forms.MessageBox]::Show(
        "Gagal menjalankan TokoKu Print Agent pada port $Port.`n$($_.Exception.Message)",
        'TokoKu Print Agent',
        [System.Windows.Forms.MessageBoxButtons]::OK,
        [System.Windows.Forms.MessageBoxIcon]::Error
    ) | Out-Null
    $mutex.ReleaseMutex()
    exit 1
}

# System Tray Icon
$tray = New-Object System.Windows.Forms.NotifyIcon
if (Test-Path $IconPath) {
    $tray.Icon = New-Object System.Drawing.Icon($IconPath)
} else {
    $tray.Icon = [System.Drawing.SystemIcons]::Application
}
$tray.Text = "TokoKu Print Agent (USB Lokal :$Port)"
$tray.Visible = $true

$menu = New-Object System.Windows.Forms.ContextMenuStrip

$miStatus = $menu.Items.Add("Aktif di 127.0.0.1:$Port")
$miStatus.Enabled = $false

$miList = $menu.Items.Add('Lihat Printer USB Terdeteksi...')
$miList.Add_Click({
    $printers = [TokoKuPrintAgent.RawPrinterHelper]::ListPrinters()
    $def = [TokoKuPrintAgent.RawPrinterHelper]::GetDefaultPrinter()
    $listText = if ($printers.Count -gt 0) { ($printers | ForEach-Object { if ($_ -eq $def) { "• $_ (Default)" } else { "• $_" } }) -join "`n" } else { '(Tidak ada printer terpasang di Windows)' }
    [System.Windows.Forms.MessageBox]::Show(
        "Printer lokal yang terdeteksi di PC ini ($($printers.Count)):`n`n$listText`n`nBuka TokoKu POS → klik Terminal di navbar atas → aktifkan Print Agent USB Lokal → Pindai Printer.",
        'TokoKu Print Agent — Daftar Printer',
        [System.Windows.Forms.MessageBoxButtons]::OK,
        [System.Windows.Forms.MessageBoxIcon]::Information
    ) | Out-Null
})

$miTest = $menu.Items.Add('Tes Cetak ke Printer Default')
$miTest.Add_Click({
    try {
        $def = [TokoKuPrintAgent.RawPrinterHelper]::GetDefaultPrinter()
        $ms = New-Object System.IO.MemoryStream
        $init = [byte[]](0x1B, 0x40, 0x1B, 0x61, 0x01)
        $ms.Write($init, 0, $init.Length)
        $txt = [System.Text.Encoding]::ASCII.GetBytes("TOKOKU PRINT AGENT`nTes Printer USB Lokal Berhasil!`nPC: $env:COMPUTERNAME`n$(Get-Date -Format 'dd/MM/yyyy HH:mm')`n`n`n")
        $ms.Write($txt, 0, $txt.Length)
        $cut = [byte[]](0x1D, 0x56, 0x42, 0x00)
        $ms.Write($cut, 0, $cut.Length)
        [TokoKuPrintAgent.RawPrinterHelper]::SendBytes($def, $ms.ToArray())
        $tray.ShowBalloonTip(3000, 'TokoKu Print Agent', "Tes cetak dikirim ke: $def", [System.Windows.Forms.ToolTipIcon]::Info)
    } catch {
        [System.Windows.Forms.MessageBox]::Show($_.Exception.Message, 'Gagal Tes Cetak', [System.Windows.Forms.MessageBoxButtons]::OK, [System.Windows.Forms.MessageBoxIcon]::Error) | Out-Null
    }
})

$menu.Items.Add('-') | Out-Null

$miExit = $menu.Items.Add('Keluar (Matikan Print Agent)')
$miExit.Add_Click({
    $tray.Visible = $false
    $server.Stop()
    [System.Windows.Forms.Application]::Exit()
})

$tray.ContextMenuStrip = $menu
$tray.ShowBalloonTip(3000, 'TokoKu Print Agent Aktif', "Siap mencetak langsung ke printer USB lokal (port $Port).", [System.Windows.Forms.ToolTipIcon]::Info)

try {
    [System.Windows.Forms.Application]::Run()
} finally {
    $tray.Visible = $false
    $tray.Dispose()
    $server.Stop()
    try { $mutex.ReleaseMutex() } catch {}
    $mutex.Dispose()
}
