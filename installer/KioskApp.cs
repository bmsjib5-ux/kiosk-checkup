// Kiosk-CheckUP.exe: เปิดโปรแกรมเป็นหน้าต่างของตัวเอง (Edge/Chrome แบบ --app) เซิร์ฟเวอร์ PHP ทำงานเบื้องหลังไม่มีหน้าต่างดำ
// คอมไพล์โดย installer\prep.php ด้วย csc.exe ของ .NET Framework 4 (มีใน Windows 10/11) ใช้ได้แค่ไวยากรณ์ C# 5
//
// วิธีใช้:  Kiosk-CheckUP.exe [พอร์ต] [lan] [nobrowser|stop] [quiet]
//   Kiosk-CheckUP.exe 8082 lan            เปิดเซิร์ฟเวอร์ (ถ้ายังไม่เปิด) แล้วเปิดหน้าต่างโปรแกรม
//   Kiosk-CheckUP.exe 8082 lan nobrowser  เปิดเซิร์ฟเวอร์อย่างเดียว (ทางลัดใน Startup)
//   Kiosk-CheckUP.exe 8082 stop [quiet]   หยุดเซิร์ฟเวอร์ (quiet = ไม่ถาม)
// ปิดหน้าต่างโปรแกรมแล้วเซิร์ฟเวอร์ยังทำงาน เพราะตู้และเครื่องอื่นใช้อยู่ · หาสาเหตุปัญหา: ใช้ start.bat หรือดู logs\server.log
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;
using System.Windows.Forms;
using Microsoft.Win32;

[assembly: AssemblyTitle("Kiosk-CheckUP")]
[assembly: AssemblyProduct("Kiosk-CheckUP")]
[assembly: AssemblyCompany("BMS")]
[assembly: AssemblyVersion("1.0.0.0")]

static class KioskApp
{
    const string PageTitle = "เจ้าหน้าที่ · ตรวจสุขภาพตามสิทธิ์"; // <title> ของ staff/index.html
    static readonly string Dir = AppDomain.CurrentDomain.BaseDirectory;
    static int port = 8082;
    static bool quiet;

    enum Page { Ours, Other, NoAnswer }

    [STAThread]
    static int Main(string[] args)
    {
        bool lan = false, noBrowser = false, stop = false;
        foreach (string a in args)
        {
            int p;
            if (int.TryParse(a, out p) && p > 0 && p < 65536) port = p;
            else if (Is(a, "lan")) lan = true;
            else if (Is(a, "nobrowser")) noBrowser = true;
            else if (Is(a, "stop")) stop = true;
            else if (Is(a, "quiet")) quiet = true;
        }
        try
        {
            if (stop) return StopServer();
            // กดไอคอนซ้ำเร็วๆ: ให้ตัวแรกเปิดเซิร์ฟเวอร์ให้เสร็จก่อน ไม่เปิดซ้อน
            using (Mutex m = new Mutex(false, "Local\\Kiosk-CheckUP-" + port))
            {
                bool own = false;
                try { own = m.WaitOne(30000); } catch (AbandonedMutexException) { own = true; }
                try { if (!EnsureServer(lan)) return 1; }
                finally { if (own) m.ReleaseMutex(); }
            }
            if (!noBrowser) OpenWindow();
            return 0;
        }
        catch (Exception e)
        {
            Say("เปิดโปรแกรมไม่สำเร็จ: " + e.Message, MessageBoxIcon.Error);
            return 1;
        }
    }

    static bool Is(string a, string b) { return string.Equals(a, b, StringComparison.OrdinalIgnoreCase); }

    static void Say(string msg, MessageBoxIcon icon)
    {
        if (!quiet) MessageBox.Show(msg, "Kiosk-CheckUP", MessageBoxButtons.OK, icon);
    }

    // ---------- เซิร์ฟเวอร์ ----------

    static bool EnsureServer(bool lan)
    {
        if (Listening())
        {
            if (Probe(15000) != Page.Other) return true; // NoAnswer = เซิร์ฟเวอร์ของเรากำลังทำงานอื่นอยู่ (PHP ทำทีละคำขอ)
            Say("พอร์ต " + port + " ถูกโปรแกรมอื่นใช้อยู่ เปิด Kiosk-CheckUP ไม่ได้\n\nปิดโปรแกรมนั้น หรือเปลี่ยนเลขพอร์ตในทางลัดของ Kiosk-CheckUP", MessageBoxIcon.Error);
            return false;
        }
        if (!File.Exists(Path.Combine(Dir, "api\\config.php")))
        {
            Say("ไม่พบไฟล์ค่าตั้ง api\\config.php\n\nคัดลอก api\\config.example.php เป็น api\\config.php แล้วเปิดใหม่", MessageBoxIcon.Error);
            return false;
        }
        string php = FindPhp();
        if (php == null)
        {
            Say("ไม่พบ php\\php.exe ให้ติดตั้ง Kiosk-CheckUP ใหม่", MessageBoxIcon.Error);
            return false;
        }
        Directory.CreateDirectory(Path.Combine(Dir, "logs"));
        // cmd ซ่อนไว้เป็นตัวส่ง log ลงไฟล์ (ตัวเปิดนี้จบไปก่อน ส่ง log เองไม่ได้)
        ProcessStartInfo si = new ProcessStartInfo(Path.Combine(Environment.SystemDirectory, "cmd.exe"),
            "/d /s /c \"\"" + php + "\" -S " + (lan ? "0.0.0.0" : "127.0.0.1") + ":" + port + " router.php >> \"" + Path.Combine(Dir, "logs\\server.log") + "\" 2>&1\"");
        si.WorkingDirectory = Dir;
        si.UseShellExecute = false;
        si.CreateNoWindow = true;
        Process proc = Process.Start(si);
        for (int i = 0; i < 100; i++) // ไม่เกิน 20 วินาที (เครื่องช้า/โปรแกรมป้องกันไวรัสตรวจครั้งแรก)
        {
            if (Listening()) return true;
            if (proc.WaitForExit(200)) break;
        }
        if (Listening()) return true;
        Say("เปิดเซิร์ฟเวอร์ไม่สำเร็จ ดูสาเหตุได้ที่\n" + Path.Combine(Dir, "logs\\server.log"), MessageBoxIcon.Error);
        return false;
    }

    static string FindPhp()
    {
        List<string> c = new List<string>();
        c.Add(Path.Combine(Dir, "php\\php.exe"));
        foreach (string d in (Environment.GetEnvironmentVariable("PATH") ?? "").Split(';'))
        {
            try { if (d.Trim() != "") c.Add(Path.Combine(d.Trim().Trim('"'), "php.exe")); } catch (ArgumentException) { }
        }
        c.Add("C:\\xampp\\php\\php.exe");
        foreach (string f in c) if (File.Exists(f)) return f;
        return null;
    }

    static bool Listening()
    {
        using (TcpClient t = new TcpClient())
        {
            try
            {
                IAsyncResult r = t.BeginConnect(IPAddress.Loopback, port, null, null);
                if (!r.AsyncWaitHandle.WaitOne(1000)) return false;
                t.EndConnect(r);
                return true;
            }
            catch (SocketException) { return false; }
        }
    }

    /// <summary>พอร์ตนี้คือ Kiosk-CheckUP จริงไหม (ดูจากหน้าเจ้าหน้าที่)</summary>
    static Page Probe(int timeout)
    {
        try
        {
            HttpWebRequest q = (HttpWebRequest)WebRequest.Create("http://127.0.0.1:" + port + "/staff/");
            q.Timeout = q.ReadWriteTimeout = timeout;
            q.Proxy = null;
            using (WebResponse r = q.GetResponse())
            using (StreamReader s = new StreamReader(r.GetResponseStream(), Encoding.UTF8))
                return s.ReadToEnd().Contains(PageTitle) ? Page.Ours : Page.Other;
        }
        catch (WebException e) { return e.Status == WebExceptionStatus.Timeout ? Page.NoAnswer : Page.Other; }
        catch (IOException) { return Page.Other; }
    }

    static int StopServer()
    {
        if (!Listening()) { Say("เซิร์ฟเวอร์ไม่ได้ทำงานอยู่", MessageBoxIcon.Information); return 0; }
        int pid = ListeningPid();
        Process p = null;
        try { if (pid > 0) p = Process.GetProcessById(pid); } catch (ArgumentException) { }
        // หยุดเฉพาะ php.exe ที่เป็นเซิร์ฟเวอร์ของระบบนี้
        if (p == null || !Is(p.ProcessName, "php") || (!FromThisFolder(p) && Probe(15000) != Page.Ours))
        {
            Say("พอร์ต " + port + " ไม่ใช่เซิร์ฟเวอร์ของ Kiosk-CheckUP จึงไม่ได้หยุดอะไร", MessageBoxIcon.Warning);
            return 1;
        }
        if (!quiet && MessageBox.Show("หยุดเซิร์ฟเวอร์ Kiosk-CheckUP ใช่ไหม\n\nตู้และเครื่องอื่นที่ต่อกับเครื่องนี้จะใช้งานไม่ได้จนกว่าจะเปิดใหม่",
                "Kiosk-CheckUP", MessageBoxButtons.YesNo, MessageBoxIcon.Question, MessageBoxDefaultButton.Button2) != DialogResult.Yes) return 0;
        p.Kill();
        p.WaitForExit(5000);
        Say("หยุดเซิร์ฟเวอร์แล้ว", MessageBoxIcon.Information);
        return 0;
    }

    static bool FromThisFolder(Process p)
    {
        try { return Is(p.MainModule.FileName, Path.Combine(Dir, "php\\php.exe")); }
        catch (System.ComponentModel.Win32Exception) { return false; }
        catch (InvalidOperationException) { return false; }
    }

    static int ListeningPid()
    {
        ProcessStartInfo si = new ProcessStartInfo(Path.Combine(Environment.SystemDirectory, "netstat.exe"), "-ano -p TCP");
        si.UseShellExecute = false;
        si.CreateNoWindow = true;
        si.RedirectStandardOutput = true;
        using (Process n = Process.Start(si))
        {
            string all = n.StandardOutput.ReadToEnd();
            foreach (string line in all.Split('\n'))
            {
                string[] f = line.Split(new char[] { ' ', '\t', '\r' }, StringSplitOptions.RemoveEmptyEntries);
                int pid;
                // ปลายทาง :0 = แถวที่กำลังรอรับ (ไม่ใช้คำว่า LISTENING เพราะบางภาษาแปล)
                if (f.Length >= 5 && f[1].EndsWith(":" + port) && f[2].EndsWith(":0") && int.TryParse(f[f.Length - 1], out pid)) return pid;
            }
        }
        return 0;
    }

    // ---------- หน้าต่างโปรแกรม ----------

    static void OpenWindow()
    {
        if (FocusExisting()) return;
        string url = "http://localhost:" + port + "/staff/";
        foreach (string b in new string[] { "msedge.exe", "chrome.exe" })
        {
            string exe = FindBrowser(b);
            if (exe == null) continue;
            ProcessStartInfo si = new ProcessStartInfo(exe, "--app=" + url);
            si.UseShellExecute = false;
            Process.Start(si);
            return;
        }
        Process.Start(url); // ไม่มี Edge/Chrome: เปิดในเบราว์เซอร์หลักของเครื่อง
    }

    static string FindBrowser(string exe)
    {
        string key = "SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\App Paths\\" + exe;
        foreach (RegistryKey root in new RegistryKey[] { Registry.CurrentUser, Registry.LocalMachine })
        {
            using (RegistryKey k = root.OpenSubKey(key))
            {
                string v = k == null ? null : k.GetValue("") as string;
                if (v != null && File.Exists(v.Trim('"'))) return v.Trim('"');
            }
        }
        return null;
    }

    delegate bool EnumProc(IntPtr h, IntPtr l);
    [DllImport("user32.dll")] static extern bool EnumWindows(EnumProc f, IntPtr l);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetWindowText(IntPtr h, StringBuilder s, int n);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetClassName(IntPtr h, StringBuilder s, int n);
    [DllImport("user32.dll")] static extern bool IsWindowVisible(IntPtr h);
    [DllImport("user32.dll")] static extern bool IsIconic(IntPtr h);
    [DllImport("user32.dll")] static extern bool ShowWindow(IntPtr h, int cmd);
    [DllImport("user32.dll")] static extern bool SetForegroundWindow(IntPtr h);

    /// <summary>มีหน้าต่างโปรแกรมเปิดอยู่แล้ว = ยกขึ้นมาแทนเปิดเพิ่ม (หน้าต่างแบบ --app ชื่อเท่ากับ title พอดี แท็บปกติมีชื่อเบราว์เซอร์ต่อท้าย)</summary>
    static bool FocusExisting()
    {
        IntPtr found = IntPtr.Zero;
        EnumWindows(delegate(IntPtr h, IntPtr l)
        {
            if (!IsWindowVisible(h)) return true;
            StringBuilder t = new StringBuilder(300), c = new StringBuilder(100);
            GetWindowText(h, t, t.Capacity);
            if (t.ToString() != PageTitle) return true;
            GetClassName(h, c, c.Capacity);
            if (!c.ToString().StartsWith("Chrome_WidgetWin")) return true;
            found = h;
            return false;
        }, IntPtr.Zero);
        if (found == IntPtr.Zero) return false;
        if (IsIconic(found)) ShowWindow(found, 9); // SW_RESTORE
        SetForegroundWindow(found);
        return true;
    }
}
