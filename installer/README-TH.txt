Kiosk-CheckUP API · วิธีติดตั้งบนเครื่องใหม่
=============================================

ชุดติดตั้งนี้มี PHP ในตัว ไม่ต้องลง XAMPP · ไม่ต้องใช้สิทธิ์แอดมิน
ลงที่  %LOCALAPPDATA%\Programs\Kiosk-CheckUP

สิ่งที่ต้องมีก่อน
-----------------
1. ฐานข้อมูลสำหรับตาราง checkup_ (MySQL/MariaDB หรือ PostgreSQL ที่มีอยู่แล้ว)
   สร้างฐานเปล่าไว้ เช่น checkup และผู้ใช้ที่สร้างตารางได้
2. ที่อยู่ฐาน HOSxP (ถ้าใช้อ่าน/เขียนฐานตรง) หรือใช้ BMS Session

ขั้นตอน
-------
1. ดับเบิลคลิก Kiosk-CheckUP-Setup-<เวอร์ชัน>.exe
2. หน้าสุดท้ายติ๊ก "แก้ค่าตั้ง api\config.php ตอนนี้" แล้วกรอก
   - 'db'            ที่อยู่ฐาน checkup_ (driver mysql หรือ pgsql, host, port, name, user, pass)
   - 'hosxp_direct'  ฐาน HOSxP (ถ้าใช้) · write_test_databases ใส่เฉพาะฐานทดสอบ
   (IP ที่ใช้ API ตู้ได้ ตัวติดตั้งถามและบันทึกให้แล้ว ดูหัวข้อ "IP ที่อนุญาต" ด้านล่าง)
   - 'rest_api'      ตู้ภายนอกที่ยิง API (สร้าง key: php\php.exe tools\new_api_key.php <ชื่อ>)
   บันทึกไฟล์
3. สร้างตาราง checkup_ และบัญชีเจ้าหน้าที่คนแรก (ครั้งเดียว) เปิด Command Prompt แล้วพิมพ์
     cd /d "%LOCALAPPDATA%\Programs\Kiosk-CheckUP"
     php\php.exe tools\init_db.php --staff admin
   ระบบถามรหัสผ่าน 2 ครั้ง (อย่างน้อย 8 ตัว) · รันซ้ำได้ ไม่ลบข้อมูล ใช้เปลี่ยนรหัสผ่านก็ได้
   (ถ้าล็อกอินด้วย BMS Session จะกด "อัปเดตโครงสร้าง" ในแท็บ "การเชื่อมต่อ" แทนก็ได้)
4. ดับเบิลคลิกไอคอน Kiosk-CheckUP บนหน้าจอหรือในเมนู Start โปรแกรมเปิดเป็นหน้าต่างของตัวเอง แล้วล็อกอิน
   (หรือเปิดเบราว์เซอร์ที่ http://localhost:8082/)
   ถ้าตอนติดตั้งไม่ได้ติ๊ก/ไม่ได้ยืนยันสิทธิ์ "เปิด Firewall" และเครื่องอื่นเข้าไม่ได้ ให้ผู้ดูแลรัน
   (PowerShell แบบ Run as administrator, remoteip = ช่วง IP ของตู้):
     netsh advfirewall firewall add rule name="Kiosk-CheckUP API 8082" dir=in action=allow protocol=TCP localport=8082 remoteip=10.91.114.0/24
5. เครื่องอื่นใช้  http://<ชื่อหรือ IP เครื่องนี้>:8082/
   REST API ตู้ภายนอก  http://<เครื่องนี้>:8082/api/v1/...  (เอกสาร docs\rest-api.html)

IP ที่อนุญาต
------------
- API ตู้ (/api/kiosk ที่หน้าตู้เรียก) รับเฉพาะ IP ในรายการ kiosk_allow_ips
  ลงครั้งแรกตัวติดตั้งถาม ตั้งต้น = เครื่องนี้ + วง LAN ของเครื่องนี้ (เช่น 10.91.114.0/24)
  ดู/แก้ภายหลัง (ไม่ต้องเปิดไฟล์ config):
    php\php.exe tools\allow_ips.php
    php\php.exe tools\allow_ips.php "127.0.0.1, ::1, 10.91.114.0/24, 192.168.5.20"
  แก้แล้วกด "หยุดเซิร์ฟเวอร์ Kiosk-CheckUP" ในเมนู Start แล้วเปิดโปรแกรมใหม่
- REST API โปรแกรมตู้ภายนอก (/api/v1) ใช้ API key (X-API-Key) ไม่ขึ้นกับรายการนี้
  จำกัด IP ต่อ key ได้ที่ 'ips' ของแต่ละ key ใน rest_api.clients
- กฎ Firewall ที่ตัวติดตั้งสร้างชื่อ "Kiosk-CheckUP API 8082" ถอนโปรแกรมแล้วกฎยังอยู่ ลบเอง:
    netsh advfirewall firewall delete rule name="Kiosk-CheckUP API 8082"
- ลงเงียบ: Kiosk-CheckUP-Setup-....exe /VERYSILENT /ALLOWIPS="127.0.0.1, ::1, 10.91.114.0/24"

เปิด / ปิดโปรแกรม
----------------
- ไอคอน Kiosk-CheckUP = เปิดเซิร์ฟเวอร์เบื้องหลัง (ถ้ายังไม่เปิด) แล้วเปิดหน้าต่างโปรแกรม
  ใช้ Microsoft Edge หรือ Google Chrome ที่มีในเครื่อง ไม่มีทั้งคู่จะเปิดในเบราว์เซอร์หลัก
- ปิดหน้าต่างโปรแกรมแล้วเซิร์ฟเวอร์ยังทำงาน เพราะตู้และเครื่องอื่นใช้อยู่
- หยุดเซิร์ฟเวอร์: เมนู Start > "หยุดเซิร์ฟเวอร์ Kiosk-CheckUP"
- เปิดไม่ขึ้น: ดู logs\server.log หรือรัน start.bat 8082 lan (แบบมีหน้าต่างดำ เห็นข้อความผิดพลาด)

เปิดเองตอนเปิดเครื่อง
---------------------
ถ้าติ๊ก "เปิด API เองตอนเปิดเครื่อง/ล็อกอิน" ไว้ ทางลัดจะอยู่ในโฟลเดอร์ Startup ของผู้ใช้
(เปิดดูด้วย Win+R แล้วพิมพ์ shell:startup) · API จะทำงานเมื่อผู้ใช้คนนี้ล็อกอินเท่านั้น
เซิร์ฟเวอร์ทำงานเบื้องหลัง ไม่มีหน้าต่างให้เห็น

เปลี่ยนพอร์ต: แก้ช่อง Target ของทางลัด  Kiosk-CheckUP.exe 8082 lan  เป็นพอร์ตอื่น (แก้ทุกทางลัดให้ตรงกัน)

เปิด visit อัตโนมัติ (ถ้าจะใช้)
------------------------------
ปิดไว้ตั้งต้น (open_visit.enabled = false) ห้ามใช้กับฐานจริงจนทีม HOSxP ยืนยัน
งานตั้งเวลาทุก 5 นาที:  powershell -ExecutionPolicy Bypass -File tools\open_visits_task.ps1

ลงทับ / ถอนการติดตั้ง
--------------------
ลงเวอร์ชันใหม่ทับได้เลย api\config.php, api\keys\ และ logs\ ไม่ถูกแตะ
ถอนการติดตั้งจาก Settings > Apps ไฟล์ค่าตั้งและ key ยังอยู่ในโฟลเดอร์ (ลบเองถ้าไม่ใช้แล้ว)
