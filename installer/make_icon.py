# -*- coding: utf-8 -*-
"""สร้างไอคอนโปรแกรม (หัวใจ + เครื่องหมายถูก บนพื้นฟ้า) จากรูปทรงชุดเดียว ใช้ทุกจุด

  python installer/make_icon.py      (ต้องมี Pillow · รันเมื่อแก้แบบเท่านั้น ไฟล์ผลลัพธ์เก็บใน repo)

ได้:  app.ico                       ทางลัด ตัวติดตั้ง และ /favicon.ico
      staff/icon.svg kiosk/icon.svg  แท็บเบราว์เซอร์
      installer/wizard-*.bmp         มุมขวาบนของหน้าต่างติดตั้ง
"""
import io
import os
import struct
from PIL import Image, ImageDraw

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
TOP, BOTTOM = (0x2F, 0x7A, 0xD6), (0x17, 0x4A, 0x8B)   # ฟ้าของหน้าเจ้าหน้าที่
GREEN = (0x1E, 0x7F, 0x4F)
WHITE = (255, 255, 255)
RADIUS = 56                                            # หน่วยบนผืน 256 x 256

# หัวใจ: จุดเริ่ม + เส้นโค้งเบซิเยร์
HEART = [(128, 214), ((104, 194), (36, 150), (36, 99)), ((36, 68), (59, 46), (87, 46)), ((104, 46), (119, 54), (128, 68)),
         ((137, 54), (152, 46), (169, 46)), ((197, 46), (220, 68), (220, 99)), ((220, 150), (152, 194), (128, 214))]
CHECK = [(84, 118), (116, 150), (174, 92)]


def heart_points(k, steps=60):
    pts, p0 = [HEART[0]], HEART[0]
    for c1, c2, p3 in HEART[1:]:
        for i in range(1, steps + 1):
            t = i / steps
            u = 1 - t
            pts.append(tuple(u**3 * p0[j] + 3 * u * u * t * c1[j] + 3 * u * t * t * c2[j] + t**3 * p3[j] for j in (0, 1)))
        p0 = p3
    return [(x * k, y * k) for x, y in pts]


def check_width(size):
    return 30 if size <= 24 else 26 if size <= 48 else 22   # ขนาดเล็กเส้นหนาขึ้นให้ยังอ่านออก


def render(size, corner=True):
    n = max(8 * size, 1024) if size < 256 else 1024
    k = n / 256
    grad = Image.linear_gradient('L').resize((n, n))
    tile = Image.composite(Image.new('RGB', (n, n), BOTTOM), Image.new('RGB', (n, n), TOP), grad)
    d = ImageDraw.Draw(tile)
    d.polygon(heart_points(k), fill=WHITE)
    w = check_width(size) * k
    pts = [(x * k, y * k) for x, y in CHECK]
    d.line(pts, fill=GREEN, width=round(w), joint='curve')
    for x, y in pts:
        d.ellipse([x - w / 2, y - w / 2, x + w / 2, y + w / 2], fill=GREEN)
    mask = Image.new('L', (n, n), 0)
    ImageDraw.Draw(mask).rounded_rectangle([0, 0, n - 1, n - 1], RADIUS * k, fill=255)
    tile.putalpha(mask)
    return tile.resize((size, size), Image.LANCZOS)


def ico_bytes(sizes):
    """ขนาดเล็กเก็บแบบ BMP (โปรแกรมเก่าอ่านได้) 256 เก็บแบบ PNG"""
    items = []
    for s in sizes:
        b = io.BytesIO()
        render(s).save(b, format='ICO', sizes=[(s, s)], bitmap_format='png' if s >= 256 else 'bmp')
        items.append((s, b.getvalue()[22:]))
    out, off = struct.pack('<HHH', 0, 1, len(items)), 6 + 16 * len(items)
    for s, data in items:
        out += struct.pack('<BBBBHHII', s % 256, s % 256, 0, 0, 1, 32, len(data), off)
        off += len(data)
    return out + b''.join(d for _, d in items)


def svg():
    path = 'M%d %d' % HEART[0] + ''.join('C' + ' '.join('%d %d' % p for p in seg) for seg in HEART[1:]) + 'Z'
    pts = ' '.join('%d,%d' % p for p in CHECK)
    h = lambda c: '#%02X%02X%02X' % c
    return ('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 256 256"><defs><linearGradient id="g" x1="0" y1="0" x2="0" y2="1">'
            '<stop stop-color="%s"/><stop offset="1" stop-color="%s"/></linearGradient></defs><rect width="256" height="256" rx="%d" fill="url(#g)"/>'
            '<path d="%s" fill="#fff"/><polyline points="%s" fill="none" stroke="%s" stroke-width="26" stroke-linecap="round" stroke-linejoin="round"/></svg>\n'
            % (h(TOP), h(BOTTOM), RADIUS, path, pts, h(GREEN)))


if __name__ == '__main__':
    with open(os.path.join(ROOT, 'app.ico'), 'wb') as f:
        f.write(ico_bytes([16, 20, 24, 32, 40, 48, 64, 128, 256]))
    for d in ('staff', 'kiosk'):
        with open(os.path.join(ROOT, d, 'icon.svg'), 'w', encoding='ascii', newline='\n') as f:
            f.write(svg())
    for s in (55, 83, 110, 138):
        bg = Image.new('RGB', (s, s), WHITE)
        pad = max(2, s // 14)
        im = render(s - 2 * pad)
        bg.paste(im, (pad, pad), im)
        bg.save(os.path.join(ROOT, 'installer', 'wizard-%d.bmp' % s))
    print('ok')
