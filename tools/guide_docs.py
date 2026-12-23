# สร้างฉบับแจกของคู่มือใน docs/ จาก staff/guide/index.html: HTML ไฟล์เดียว (ฝังรูป) + PDF
#   python tools/guide_docs.py        ต้องมี Microsoft Edge (ใช้พิมพ์ PDF)
import base64, os, pathlib, re, subprocess, tempfile

root = pathlib.Path(__file__).resolve().parent.parent
src = root / 'staff' / 'guide'
html = (src / 'index.html').read_text(encoding='utf-8')
data = lambda p: 'data:image/jpeg;base64,' + base64.b64encode((src / p).read_bytes()).decode()
html = html.replace('<link rel="stylesheet" href="guide.css">', '<style>\n' + (src / 'guide.css').read_text(encoding='utf-8') + '</style>')
html = re.sub(r'\s*<link rel="icon"[^>]*>', '', html)
html = re.sub(r'<a href="img/[^"]+" target="_blank"[^>]*>(<img [^>]*>)</a>', r'\1', html)
html = re.sub(r'src="(img/[^"]+)"', lambda m: 'src="' + data(m.group(1)) + '"', html)
out = root / 'docs' / 'คู่มือเจ้าหน้าที่.html'
out.write_text(html, encoding='utf-8', newline='\n')

edge = next(p for p in (os.path.expandvars(r'%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe'),
                        os.path.expandvars(r'%ProgramFiles%\Microsoft\Edge\Application\msedge.exe')) if os.path.exists(p))
with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as tmp:
    subprocess.run([edge, '--headless', '--disable-gpu', '--no-pdf-header-footer', '--user-data-dir=' + tmp, '--virtual-time-budget=8000',
                    '--print-to-pdf=' + str(out.with_suffix('.pdf')), out.as_uri()], check=True, capture_output=True, timeout=90)
print('docs: html', out.stat().st_size // 1024, 'KB, pdf', out.with_suffix('.pdf').stat().st_size // 1024, 'KB')
