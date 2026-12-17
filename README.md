# Workload Overview

ระบบบริหารจัดการและติดตามภาระงานของ **งานบริหารเทคโนโลยีสารสนเทศและนวัตกรรม** (IT & Innovation Management) พัฒนาด้วย PHP (PDO / SQL Server & MySQL) ร่วมกับ Kanban Board, ปฏิทินทีม, ปฏิทิน Timeline และการส่งออกข้อมูลเป็น Excel (`.xlsx`) โดยเชื่อมต่อการยืนยันตัวตนผ่านระบบ SSO และดึงรายการแจ้งซ่อมจากระบบ Helpdesk มาแสดงผลร่วมกันในหน้าเดียว

---

## ✨ ฟีเจอร์หลัก (Features)

- **Kanban Board ติดตามสถานะงาน**
  - แบ่งสถานะงานชัดเจน: `สิ่งที่รอดำเนินการ`, `กำลังดำเนินการ`, `งาน MA`, `เสร็จแล้ว`, `งานตก timeline` และ `งานพัฒนาแล้วไม่ได้ใช้จริง` (สามารถกดซ่อน/แสดงคอลัมน์งานที่ไม่ได้ใช้จริงได้)
  - แสดงสถิติภาพรวม (ภาระงานทั้งหมด, เสร็จแล้ว, ล่าช้าเลยกำหนด) พร้อมคลิกกรองตามการ์ดสถิติได้ทันที
  - รองรับการกรองข้อมูลหลายมิติ: ค้นหาชื่องาน/รหัส, ประเภทงาน (`Dev`, `Support`, `Network`, `งานช่าง`, `จัดซื้อจัดจ้าง`), พนักงานผู้รับผิดชอบ, เดือน/ปี, หัวข้อการประเมินหลัก/ย่อย และแหล่งที่มาของงาน (`เพิ่มเอง` / `Helpdesk`)
- **จัดการภาระงานและไฟล์แนบ**
  - เพิ่ม/แก้ไข/ลบภาระงาน พร้อมรองรับผู้รับผิดชอบหลายคน (Multi-select)
  - กรณีเลือกประเภทงานเป็น `Dev` จะบังคับให้ระบุ **ระบบงาน (Development Type)** และหากเลือก `ดึงข้อมูลสารสนเทศ (Export Data)` จะมี Dropdown ย่อยให้เลือกประเภทข้อมูลที่ดึง
  - กรณีเลือกสถานะเป็น `งาน MA` สามารถกำหนดรอบการทำงาน (Routine) เช่น ทำทุกวัน, รายวันในสัปดาห์, รายสัปดาห์, รายเดือน, รายปี
  - แนบไฟล์/รูปภาพประกอบงาน และระบบความคิดเห็น (Comments) พร้อมแนบไฟล์ในแต่ละงานได้
- **มุมมองปฏิทินและ Timeline**
  - **ปฏิทินทีม (Team Calendar)**: แสดงตารางงานรายเดือนของทีม
  - **ปฏิทิน Timeline**: แสดงแผนภูมิช่วงเวลาการทำงานด้วย `vis-timeline` พร้อมตัวกรองรายบุคคล/ทุกคน และซ่อนคอลัมน์รายชื่ออัตโนมัติตามตัวกรอง
- **ดึงข้อมูลจาก Helpdesk อัตโนมัติ (Read-only)**
  - ดึงใบงานไอที (`case_type = 'it'`) จากฐานข้อมูล MySQL ของระบบ Helpdesk มาแสดงร่วมกับงานที่บันทึกเองบน Kanban Board และ Timeline
- **ส่งออกรายงาน Excel**
  - ส่งออกข้อมูลภาระงานทั้งหมดเป็นไฟล์ `.xlsx` ด้วย SheetJS (รองรับภาษาไทย และจัดรูปแบบวันที่เป็น `DD/MM/YYYY`) พร้อม fallback เป็น `.csv` (UTF-8 BOM)
- **ระบบยืนยันตัวตน (SSO Authentication)**
  - รองรับการเข้าสู่ระบบผ่าน Med SSO และตรวจสอบ Token ฝั่ง Server ด้วย cURL พร้อม CA Bundle (`certs/cacert.pem`)

---

## 🛠️ เทคโนโลยีที่ใช้ (Tech Stack)

- **Backend**: PHP 8.x (PDO SQLSRV / PDO MySQL หรือ MySQLi, cURL)
- **Database**:
  - **Microsoft SQL Server** — ฐานข้อมูลหลักสำหรับเก็บภาระงาน (`workload_overview_tasks`) และความคิดเห็น (`workload_overview_comments`)
  - **MySQL** — เชื่อมต่อแบบอ่านอย่างเดียว (Read-only) เพื่อดึงข้อมูลบุคลากรและใบงานจากระบบ Helpdesk (`user`, `case_work`)
- **Frontend**: HTML5, CSS3, Vanilla JavaScript
- **Libraries (CDN)**:
  - [Vis Timeline](https://visjs.github.io/vis-timeline/) — แสดงผล Timeline
  - [SheetJS (`xlsx`)](https://sheetjs.com/) — ส่งออกไฟล์ Excel (`.xlsx`)
  - [Chart.js](https://www.chartjs.org/) — กราฟและรายงาน
  - [Font Awesome 6](https://fontawesome.com/) & Google Fonts (`Prompt`)

---

## 📁 โครงสร้างไฟล์ (Project Structure)

```text
workload_overview/
├── certs/
│   └── cacert.pem          # ใบรับรอง SSL CA Bundle สำหรับตรวจสอบ HTTPS กับระบบ SSO
├── uploads/                # โฟลเดอร์เก็บไฟล์แนบ (ถูกเพิกเฉยใน .gitignore)
├── .gitignore              # กำหนดไฟล์ที่ไม่อัปโหลดขึ้น Git (config.php, uploads/, ฯลฯ)
├── callback.php            # หน้ารับค่าและตรวจสอบ Token จากระบบ Med SSO
├── config.example.php      # ไฟล์ตัวอย่างการตั้งค่า Database, SSO และรายชื่อพนักงาน
├── index.php               # หน้าหลัก Dashboard, Kanban Board, Timeline และ API Endpoints
├── login.php               # หน้าส่งต่อไปยัง Med SSO Login
├── logout.php              # หน้าออกจากระบบและล้าง Session
└── README.md               # เอกสารแนะนำการใช้งานและติดตั้งโปรเจกต์
```

---

## 🚀 การติดตั้งและตั้งค่า (Setup & Installation)

### 1. ความต้องการของระบบ (Prerequisites)
- PHP 8.0 ขึ้นไป พร้อม Extension:
  - `pdo_sqlsrv` (สำหรับเชื่อมต่อ SQL Server)
  - `pdo_mysql` หรือ `mysqli` (สำหรับเชื่อมต่อ MySQL Helpdesk)
  - `curl`, `mbstring`, `json`
- Web Server (เช่น IIS หรือ Apache/Nginx)

### 2. คัดลอกโปรเจกต์และตั้งค่า `config.php`
1. Clone repository นี้ไปยังโฟลเดอร์ Web Server ของคุณ:
   ```bash
   git clone https://github.com/fangfang0410/workload_overview.git
   cd workload_overview
   ```
2. คัดลอกไฟล์ `config.example.php` เป็น `config.php`:
   ```bash
   copy config.example.php config.php
   ```
   *(หรือ `cp config.example.php config.php` บน Linux/macOS)*
3. เปิดไฟล์ `config.php` แล้วกรอกข้อมูลให้ตรงกับสภาพแวดล้อมจริง:
   - `$serverName`, `$database`, `$username`, `$password` (SQL Server)
   - `$helpdeskServer`, `$helpdeskDB`, `$helpdeskUser`, `$helpdeskPass` (MySQL Helpdesk)
   - `$sso_client_id`, `$sso_redirect_uri`, `$sso_login_url`, `$sso_api_base_url` (Med SSO)
   - `$employees` (รายชื่อและ Username ของสมาชิกในทีม)

### 3. เตรียมฐานข้อมูล SQL Server
ระบบจะสร้างตาราง `workload_overview_comments` ให้อัตโนมัติเมื่อเปิดใช้งานครั้งแรก ส่วนตารางหลัก `workload_overview_tasks` สามารถสร้างได้ด้วย SQL ตัวอย่างดังนี้:

```sql
CREATE TABLE workload_overview_tasks (
    id INT IDENTITY(1,1) PRIMARY KEY,
    username NVARCHAR(255) NOT NULL,
    title NVARCHAR(500) NOT NULL,
    description NVARCHAR(MAX) NULL,
    type NVARCHAR(50) DEFAULT 'manual',
    category NVARCHAR(50) DEFAULT 'support',
    status NVARCHAR(100) DEFAULT N'สิ่งที่รอดำเนินการ',
    assigned_by NVARCHAR(255) NULL,
    start_date DATETIME NULL,
    due_date DATETIME NULL,
    end_date DATETIME NULL,
    duration NVARCHAR(100) NULL,
    received_date DATE NULL,
    image_path NVARCHAR(MAX) NULL,
    routine_config NVARCHAR(MAX) NULL,
    main_eval_topic NVARCHAR(255) NULL,
    sub_eval_topic NVARCHAR(255) NULL,
    development_type NVARCHAR(100) NULL,
    priority INT DEFAULT 0
);
```

### 4. สิทธิ์ของโฟลเดอร์อัปโหลด
ตรวจสอบให้แน่ใจว่าโฟลเดอร์ `uploads/` มีสิทธิ์สำหรับเขียนไฟล์ (`Write Permission`) เพื่อให้ผู้ใช้งานสามารถแนบรูปภาพและเอกสารในภาระงานหรือความคิดเห็นได้

---

## 🔒 ความปลอดภัย (Security Notes)

- **ห้าม Commit ไฟล์ `config.php`** หรือไฟล์ที่มีรหัสผ่านขึ้น GitHub เด็ดขาด (กำหนดไว้ใน `.gitignore` แล้ว)
- ไฟล์แนบของผู้ใช้งานใน `uploads/` และไฟล์ตั้งค่าเฉพาะเซิร์ฟเวอร์ (เช่น `web.config`) ถูกกันไว้ใน `.gitignore` เพื่อป้องกันข้อมูลภายในรั่วไหล
- หากต้องการใช้งานกับสภาพแวดล้อมอื่น ให้แก้ไขเพียงไฟล์ `config.php` และตรวจสอบว่า `certs/cacert.pem` ยังอยู่ในตำแหน่งที่อ่านได้สำหรับการตรวจสอบ SSL ของ SSO
