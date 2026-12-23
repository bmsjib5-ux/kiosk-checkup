<?php
// แปลงเอกสาร Markdown ใน docs/ เป็น HTML ไฟล์เดียว (สารบัญ+ค้นหา ป้าย ปุ่มคัดลอก รองรับมือถือ/พิมพ์) ชุดสีหน้าเจ้าหน้าที่
// วิธีใช้:  php tools/md_to_html.php docs/rest-api.md            -> docs/rest-api.html
//          php tools/md_to_html.php docs/rest-api.md out.html
// แก้เนื้อหาที่ไฟล์ .md แล้วรันใหม่ ห้ามแก้ไฟล์ .html เอง
// รองรับ Markdown เท่าที่ docs/ ใช้: หัวข้อ # ## ### ####, ตาราง |, ``` code ```, - / 1. รายการ (ย่อยด้วยการเว้น 2 ช่อง), > คำโปรย, `code`, **ตัวหนา**

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$src = $argv[1] ?? '';
if ($src === '' || !is_file($src)) {
    fwrite(STDERR, "ใช้: php tools/md_to_html.php docs/xxx.md [ปลายทาง.html]\n");
    exit(1);
}
$out = $argv[2] ?? preg_replace('/\.md$/i', '', $src) . '.html';

$md = str_replace("\r\n", "\n", file_get_contents($src));
[$title, $body, $toc] = MdDoc::convert($md);
file_put_contents($out, MdDoc::page($title, $body, $toc, basename($src)));
echo "เขียน $out (" . strlen(file_get_contents($out)) . " ไบต์, สารบัญ " . count($toc) . " หัวข้อ)\n";

final class MdDoc
{
    /** หัวข้อย่อยที่ซ้ำกันหลายที่ ไม่ใส่สารบัญ */
    private const REPEATED_H3 = ['พารามิเตอร์', 'ตัวอย่างคำขอ', 'ตอบกลับ', 'หมายเหตุ'];

    private const BADGES = ['✅' => ['ok', 'ยืนยันแล้ว'], '🔎' => ['found', 'พบในโปรแกรม'], '📝' => ['draft', 'ร่าง']];

    private static array $used = [];

    public static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function slug(string $text): string
    {
        $s = preg_replace('/<[^>]+>|[`*]/u', '', $text);
        $s = trim(preg_replace('/[^\p{L}\p{M}\p{N}_]+/u', '-', mb_strtolower($s)), '-');
        $s = $s === '' ? 'sec' : $s;
        $base = $s;
        for ($n = 2; isset(self::$used[$s]); $n++) {
            $s = "$base-$n";
        }
        self::$used[$s] = true;
        return $s;
    }

    /** inline: `code` (GET/POST นำหน้าเป็นป้ายสี), **ตัวหนา**, (ตั้งแต่ vX) เป็นป้าย, ป้ายสถานะ */
    public static function inline(string $text): string
    {
        $codes = [];
        $t = preg_replace_callback('/`([^`]+)`/u', function ($m) use (&$codes) {
            $c = $m[1];
            if (preg_match('/^(GET|POST|PUT|DELETE|OPTIONS) (\S.*)$/', $c, $mm)) {
                $codes[] = '<span class="method ' . strtolower($mm[1]) . '">' . $mm[1] . '</span><code>' . self::h($mm[2]) . '</code>';
            } else {
                $codes[] = '<code>' . self::h($c) . '</code>';
            }
            return "\x01" . (count($codes) - 1) . "\x01";
        }, $text);
        $t = self::h($t);
        $t = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $t);
        $t = preg_replace('/\(ตั้งแต่ (v[\d.]+)\)/u', '<span class="since" title="มีตั้งแต่รุ่น $1">ตั้งแต่ $1</span>', $t);
        foreach (self::BADGES as $emo => [$cls, $label]) {
            $t = str_replace($emo, '<span class="badge ' . $cls . '" title="' . $label . '">' . $emo . '</span>', $t);
        }
        return preg_replace_callback("/\x01(\d+)\x01/", function ($m) use ($codes) { return $codes[(int)$m[1]]; }, $t);
    }

    /** ระบายสี JSON แบบง่าย (คีย์ / ข้อความ / ตัวเลข / true false null) */
    private static function json(string $code): string
    {
        $re = '/("(?:[^"\\\\]|\\\\.)*")(\s*:)?|\b(true|false|null)\b|(-?\b\d+(?:\.\d+)?\b)/u';
        $out = '';
        $pos = 0;
        preg_match_all($re, $code, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($all as $m) {
            $off = $m[0][1];
            $out .= self::h(substr($code, $pos, $off - $pos));
            if (isset($m[1]) && $m[1][1] >= 0 && $m[1][0] !== '') {
                $isKey = isset($m[2]) && $m[2][1] >= 0 && $m[2][0] !== '';
                $out .= '<span class="' . ($isKey ? 'tk' : 'ts') . '">' . self::h($m[1][0]) . '</span>' . ($isKey ? self::h($m[2][0]) : '');
            } elseif (isset($m[3]) && $m[3][1] >= 0 && $m[3][0] !== '') {
                $out .= '<span class="tl">' . $m[3][0] . '</span>';
            } else {
                $out .= '<span class="tn">' . self::h($m[0][0]) . '</span>';
            }
            $pos = $off + strlen($m[0][0]);
        }
        return $out . self::h(substr($code, $pos));
    }

    private static function code(string $lang, string $code): string
    {
        $lang = strtolower(trim($lang));
        $body = $lang === 'json' ? self::json($code) : self::h($code);
        $label = ['' => 'ข้อความ', 'json' => 'JSON', 'powershell' => 'PowerShell', 'bash' => 'curl', 'csharp' => 'C#', 'js' => 'JavaScript'][$lang] ?? strtoupper($lang);
        return '<div class="code"><div class="code-bar"><span>' . self::h($label) . '</span>'
            . '<button type="button" class="copy">คัดลอก</button></div><pre><code>' . $body . '</code></pre></div>';
    }

    private static function table(array $rows): string
    {
        $cells = function (string $line): array {
            // แบ่งด้วย | ที่ไม่อยู่ใน `code`
            $line = trim(trim($line), '|');
            $parts = preg_split('/\|(?=(?:[^`]*`[^`]*`)*[^`]*$)/u', $line);
            return array_map('trim', $parts);
        };
        $head = '';
        foreach ($cells($rows[0]) as $c) {
            $head .= '<th>' . self::inline($c) . '</th>';
        }
        $body = '';
        foreach (array_slice($rows, 2) as $r) {
            $body .= '<tr>';
            foreach ($cells($r) as $c) {
                $body .= '<td>' . self::inline($c) . '</td>';
            }
            $body .= '</tr>';
        }
        return '<div class="table"><table><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>';
    }

    /** รายการ - / 1. พร้อมรายการย่อย (เว้นหน้า 2 ช่องขึ้นไป) */
    private static function listBlock(array $lines): string
    {
        $html = '';
        $stack = [];
        foreach ($lines as [$indent, $ordered, $text]) {
            $tag = $ordered ? 'ol' : 'ul';
            while ($stack && $indent < end($stack)[0]) {
                $html .= '</li></' . array_pop($stack)[1] . '>';
            }
            if (!$stack || $indent > end($stack)[0]) {
                $html .= "<$tag>";
                $stack[] = [$indent, $tag];
            } else {
                $html .= '</li>';
            }
            $html .= '<li>' . self::inline($text);
        }
        while ($stack) {
            $html .= '</li></' . array_pop($stack)[1] . '>';
        }
        return $html;
    }

    public static function convert(string $md): array
    {
        self::$used = [];
        $lines = explode("\n", $md);
        $out = [];
        $toc = [];
        $title = '';
        $para = [];
        $open = false;
        $flush = function () use (&$para, &$out) {
            if ($para) {
                $out[] = '<p>' . implode('<br>', array_map([self::class, 'inline'], $para)) . '</p>';
                $para = [];
            }
        };
        $n = count($lines);
        for ($i = 0; $i < $n;) {
            $line = $lines[$i];
            if (strncmp($line, '```', 3) === 0) {
                $flush();
                $lang = substr($line, 3);
                $buf = [];
                for ($i++; $i < $n && strncmp($lines[$i], '```', 3) !== 0; $i++) {
                    $buf[] = $lines[$i];
                }
                $out[] = self::code($lang, implode("\n", $buf));
                $i++;
                continue;
            }
            if (preg_match('/^(#{1,4})\s+(.*)$/u', $line, $m)) {
                $flush();
                $level = strlen($m[1]);
                $text = $m[2];
                if ($level === 1) {
                    $title = preg_replace('/[`*]/', '', $text);
                    $out[] = '<h1>' . self::inline($text) . '</h1>';
                } else {
                    $sid = self::slug($text);
                    if ($level === 2) {
                        $out[] = ($open ? '</section>' : '') . '<section>';
                        $open = true;
                    }
                    $repeated = false;
                    foreach (self::REPEATED_H3 as $p) {
                        $repeated = $repeated || strpos($text, $p) === 0;
                    }
                    if ($level === 2 || ($level === 3 && !$repeated)) {
                        $toc[] = [$level, $sid, self::inline($text)];
                    }
                    $out[] = "<h$level id=\"$sid\"><a class=\"anchor\" href=\"#$sid\" aria-hidden=\"true\" tabindex=\"-1\">#</a>" . self::inline($text) . "</h$level>";
                }
                $i++;
                continue;
            }
            if (isset($line[0]) && $line[0] === '|') {
                $flush();
                $rows = [];
                for (; $i < $n && isset($lines[$i][0]) && $lines[$i][0] === '|'; $i++) {
                    $rows[] = $lines[$i];
                }
                $out[] = self::table($rows);
                continue;
            }
            if (isset($line[0]) && $line[0] === '>') {
                $flush();
                $buf = [];
                for (; $i < $n && isset($lines[$i][0]) && $lines[$i][0] === '>'; $i++) {
                    $buf[] = self::inline(trim(substr($lines[$i], 1)));
                }
                $out[] = '<div class="callout">' . implode('<br>', $buf) . '</div>';
                continue;
            }
            if (preg_match('/^( *)(-|\d+\.)\s+(.*)$/u', $line)) {
                $flush();
                $items = [];
                for (; $i < $n; $i++) {
                    if (preg_match('/^( *)(-|\d+\.)\s+(.*)$/u', $lines[$i], $m)) {
                        $items[] = [strlen($m[1]), $m[2] !== '-', $m[3]];
                    } elseif ($items && preg_match('/^ {2,}\S/', $lines[$i])) {
                        $items[count($items) - 1][2] .= ' ' . trim($lines[$i]);
                    } else {
                        break;
                    }
                }
                $out[] = self::listBlock($items);
                continue;
            }
            if (trim($line) === '' || trim($line) === '---') {
                $flush();
                $i++;
                continue;
            }
            $para[] = trim($line);
            $i++;
        }
        $flush();
        if ($open) {
            $out[] = '</section>';
        }
        return [$title, implode("\n", $out), $toc];
    }

    public static function page(string $title, string $body, array $toc, string $srcName): string
    {
        $nav = '';
        foreach ($toc as [$lvl, $sid, $text]) {
            $nav .= "<a class=\"l$lvl\" href=\"#$sid\">$text</a>";
        }
        $legend = '';
        if (preg_match('/class="badge /', $body)) {
            $legend = '<div class="legend"><strong>ป้ายสถานะ</strong>';
            foreach (self::BADGES as $emo => [$cls, $label]) {
                $legend .= "<div><span class=\"badge $cls\">$emo</span> $label</div>";
            }
            $legend .= '</div>';
        }
        $t = self::h($title);
        $css = self::CSS;
        $js = self::JS;
        $src = self::h($srcName);
        return <<<HTML
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>$t</title>
<meta name="claude:search" content="$t: เอกสารอ้างอิงแบบหน้าเดียวภาษาไทย อ่านหัวข้อ ตารางพารามิเตอร์ รหัสข้อผิดพลาด และตัวอย่างคำขอ/คำตอบ JSON ได้ในหน้าเดียว มีสารบัญด้านซ้ายพร้อมช่องค้นหาหัวข้อ และกล่องโค้ดสีเข้มพร้อมปุ่มคัดลอก สีฟ้าและเขียวบนพื้นขาว คล้ายหน้าเอกสาร API reference">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@400;600;700&display=swap" rel="stylesheet">
<style>$css</style>
</head>
<body>
<div class="layout">
<nav aria-label="สารบัญ">
<div class="brand">$t</div>
<input id="q" type="search" placeholder="ค้นหาหัวข้อ เช่น lookup, error" aria-label="ค้นหาหัวข้อ">
$nav
$legend
</nav>
<main>
$body
<p class="meta">สร้างจาก $src ด้วย tools/md_to_html.php · แก้ที่ไฟล์ .md แล้วรันใหม่ · ตัวอย่างทุกค่าเป็นข้อมูลจำลอง</p>
</main>
</div>
<button type="button" class="menu-btn">สารบัญ</button>
<script>$js</script>
</body>
</html>

HTML;
    }

    private const CSS = <<<'CSS'
:root{--blue:#1F5FAF;--blue-d:#174A8B;--blue-l:#EAF2FC;--green:#1E7F4F;--green-l:#E6F4EC;
--bg:#F4F7FB;--ink:#14213D;--muted:#4A5873;--line:#D5DEEA;--err:#B42318;--warn:#8A5300;--warn-l:#FFF6E5;
--code-bg:#0F1B2D;--code-ink:#E6EDF6}
*{box-sizing:border-box}
html{scroll-behavior:smooth;scroll-padding-top:16px}
body{margin:0;font:17px/1.7 "IBM Plex Sans Thai","Leelawadee UI","Segoe UI",sans-serif;color:var(--ink);background:var(--bg)}
.layout{display:grid;grid-template-columns:300px minmax(0,1fr);min-height:100vh}
nav{position:sticky;top:0;height:100vh;overflow:auto;background:#fff;border-right:1px solid var(--line);padding:20px 16px}
nav .brand{font-weight:700;color:var(--blue-d);font-size:18px;line-height:1.35;margin-bottom:12px}
nav input{width:100%;font:inherit;font-size:15px;min-height:44px;padding:8px 12px;border:1px solid var(--line);border-radius:8px;margin-bottom:12px}
nav a{display:block;color:var(--ink);text-decoration:none;font-size:15px;padding:6px 10px;border-radius:6px;line-height:1.4}
nav a.l3{padding-left:24px;color:var(--muted)}
nav a:hover{background:var(--blue-l)}
nav a.active{background:var(--blue);color:#fff}
nav a.active code{background:#ffffff33;color:#fff}
nav .legend{margin-top:16px;border-top:1px solid var(--line);padding-top:12px;font-size:15px}
main{padding:28px 40px 80px;max-width:1120px}
h1{font-size:30px;color:var(--blue-d);margin:0 0 12px;line-height:1.3}
h2{font-size:24px;color:var(--blue-d);margin:16px 0 12px;line-height:1.35}
h3{font-size:19px;margin:28px 0 8px}
h4{font-size:17px;margin:20px 0 6px}
.anchor{color:var(--line);text-decoration:none;margin-right:6px;font-weight:400}
h2:hover .anchor,h3:hover .anchor{color:var(--blue)}
section{background:#fff;border:1px solid var(--line);border-radius:12px;padding:4px 28px 20px;margin:20px 0}
code{font-family:"Cascadia Mono",Consolas,monospace;font-size:.88em;background:var(--blue-l);color:var(--blue-d);padding:1px 6px;border-radius:5px;word-break:break-word}
.method{display:inline-block;font:600 13px/1.6 "Cascadia Mono",Consolas,monospace;color:#fff;border-radius:5px 0 0 5px;padding:1px 7px;vertical-align:1px}
.method+code{border-radius:0 5px 5px 0}
.method.get{background:var(--green)}.method.post{background:var(--blue)}.method.delete{background:var(--err)}.method.put,.method.options{background:var(--warn)}
.since{display:inline-block;font-size:14px;font-weight:600;color:var(--green);background:var(--green-l);border-radius:20px;padding:0 10px;vertical-align:2px}
.code{margin:12px 0;border-radius:10px;overflow:hidden;border:1px solid #1d2b42}
.code-bar{display:flex;justify-content:space-between;align-items:center;background:#1B2A44;color:#A9B8D0;font-size:15px;padding:4px 8px 4px 14px}
.copy{font:inherit;font-size:15px;min-height:44px;min-width:88px;border:1px solid #3A4E70;background:#22365A;color:#fff;border-radius:8px;cursor:pointer}
.copy:hover{background:var(--blue)}
.copy.done{background:var(--green);border-color:var(--green)}
pre{margin:0;padding:14px 16px;background:var(--code-bg);color:var(--code-ink);overflow:auto;font:15px/1.55 "Cascadia Mono",Consolas,monospace}
pre code{background:none;color:inherit;padding:0;font-size:inherit;word-break:normal}
.tk{color:#8EC5FF}.ts{color:#9FE3A9}.tn{color:#F7C66B}.tl{color:#F59BB0}
.table{overflow-x:auto;margin:12px 0}
table{border-collapse:collapse;width:100%;font-size:16px}
th{background:var(--blue-l);color:var(--blue-d);text-align:left;font-weight:600}
th,td{border:1px solid var(--line);padding:8px 10px;vertical-align:top}
tbody tr:nth-child(even){background:#FAFCFE}
td:first-child code{white-space:nowrap}
.callout{background:var(--green-l);border-left:5px solid var(--green);padding:12px 16px;border-radius:8px;margin:12px 0}
.badge{display:inline-block;border-radius:6px;padding:0 4px}
.badge.ok{background:var(--green-l)}.badge.found{background:var(--blue-l)}.badge.draft{background:var(--warn-l)}
ul,ol{padding-left:24px}
li{margin:4px 0}
.meta{color:var(--muted);font-size:15px;margin-top:40px}
.menu-btn{display:none}
@media (max-width:900px){
 .layout{display:block}
 nav{position:fixed;inset:0 20% 0 0;transform:translateX(-100%);transition:transform .2s;z-index:10;box-shadow:0 0 30px #0003}
 nav.open{transform:none}
 .menu-btn{display:block;position:fixed;right:16px;bottom:16px;z-index:11;min-height:52px;padding:0 20px;font:inherit;border:0;border-radius:26px;background:var(--blue);color:#fff;box-shadow:0 4px 14px #0004}
 main{padding:20px 12px 90px}
 section{padding:4px 14px 16px}
 h1{font-size:25px}
}
@media print{nav,.menu-btn,.copy{display:none}.layout{display:block}main{padding:0;max-width:none}section{border:0;padding:0}pre{white-space:pre-wrap}.code{break-inside:avoid}}
CSS;

    private const JS = <<<'JS'
document.querySelectorAll('.copy').forEach(b=>b.addEventListener('click',async()=>{
  const t=b.closest('.code').querySelector('pre').innerText;
  try{await navigator.clipboard.writeText(t)}catch(e){const a=document.createElement('textarea');a.value=t;document.body.append(a);a.select();document.execCommand('copy');a.remove()}
  b.textContent='คัดลอกแล้ว';b.classList.add('done');setTimeout(()=>{b.textContent='คัดลอก';b.classList.remove('done')},1500);
}));
const nav=document.querySelector('nav'),links=[...nav.querySelectorAll('a[href^="#"]')];
document.querySelector('.menu-btn').addEventListener('click',()=>nav.classList.toggle('open'));
links.forEach(a=>a.addEventListener('click',()=>nav.classList.remove('open')));
document.getElementById('q').addEventListener('input',e=>{const q=e.target.value.trim().toLowerCase();
  links.forEach(a=>a.style.display=!q||a.textContent.toLowerCase().includes(q)?'':'none')});
const map=new Map(links.map(a=>[decodeURIComponent(a.getAttribute('href').slice(1)),a]));
const io=new IntersectionObserver(es=>es.forEach(e=>{if(e.isIntersecting){const a=map.get(e.target.id);
  if(a){links.forEach(l=>l.classList.remove('active'));a.classList.add('active')}}}),{rootMargin:'0px 0px -75% 0px'});
document.querySelectorAll('h2[id],h3[id]').forEach(h=>io.observe(h));
JS;
}
