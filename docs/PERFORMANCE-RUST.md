# تحسين الأداء + خدمة Rust + PostgreSQL على Railway

## 0. ماذا تغيّر في المشروع

| الملف | التغيير | لماذا |
|---|---|---|
| `backend/Dockerfile` | تفعيل **OPcache** + `php artisan optimize` عند الإقلاع | كان PHP يعيد ترجمة كود Laravel في كل طلب، ويعيد قراءة الإعدادات في كل طلب |
| `backend/.env.example` | شرح `DB_URL` لقاعدة Railway | الاتصال بالقاعدة عبر الشبكة الخاصة لـ Railway |
| `rust-api-fichiers/` | ملفات خدمة Laravel Rust (قراءة فقط) | `/api/books` و`/api/categories` و`/api/hero` |
| `.github/workflows/backup-neon.yml` | الآن: Railway ← نسخة → Neon + ملف مشفّر | Railway رئيسية، Neon احتياط |
| `.github/workflows/migration-neon-vers-railway.yml` | جديد، يُشغَّل مرة واحدة | نقل البيانات الحالية من Neon إلى Railway |
| `scripts/benchmark.sh` | جديد | مقارنة PHP مع Rust بالأرقام |

> مهم: لكي تكون المقارنة عادلة، انشر تعديل `backend/Dockerfile` أولاً، ثم قِس PHP، ثم قارنه مع Rust.

---

## 1. PostgreSQL على Railway (القاعدة الرئيسية)

1. في مشروع Railway: **+ New → Database → PostgreSQL**.
2. افتح خدمة Postgres → **Variables**، وانسخ `DATABASE_PUBLIC_URL`.
3. في GitHub → **Settings → Secrets and variables → Actions** أضف:
   - `RAILWAY_DATABASE_URL` = قيمة `DATABASE_PUBLIC_URL`
   - `NEON_DATABASE_URL` و`BACKUP_PASSPHRASE` (موجودان من قبل)
4. **نقل البيانات (مرة واحدة):** GitHub → **Actions → Migration Neon → Railway → Run workflow**، واكتب `MIGRER`.
   - يرفض الـ workflow إذا كانت Railway تحتوي على كتب من قبل، إلا إذا فعّلت خيار «écraser».
   - في آخره يطبع عدد المستخدمين والكتب والإعارات في القاعدتين للمقارنة.
5. في خدمة **backend** على Railway → **Variables**:
   ```
   DB_URL=${{Postgres.DATABASE_URL}}
   DB_SSLMODE=prefer
   ```
   (`DB_URL` تأخذ الأولوية على `DB_HOST` و`DB_PASSWORD`... القديمة.) أعد النشر، ثم جرّب الموقع: تسجيل الدخول، الكتالوج، الإعارة.
6. **النسخ الاحتياطي** يعمل تلقائياً كل ليلة على 02:30 UTC:
   - Railway → `pg_dump` → يستبدل محتوى Neon بالكامل (في معاملة واحدة: إذا وقع خطأ تبقى نسخة الليلة السابقة)
   - ملف مشفّر يُحتفظ به 30 يوماً في GitHub Artifacts
   - جرّبه مرة يدوياً: **Actions → Sauvegarde Railway → Neon → Run workflow**
7. **في حالة طوارئ** (Railway معطّلة): ضع في خدمة backend `DB_URL` = رابط Neon، وستعمل ببيانات الليلة السابقة.

---

## 2. خدمة Rust (Laravel Rust، beta)

### أ. الإنشاء محلياً (Windows)
```powershell
# مرة واحدة: Rust + Laravel CLI
winget install Rustlang.Rustup
powershell -ExecutionPolicy Bypass -c "irm https://laravel.com/install.ps1 | iex"

cd "C:\Users\LENOVO\Desktop\El Hodaygi"
laravel new rust-api --rust
Copy-Item -Recurse -Force rust-api-fichiers\* rust-api\
Copy-Item -Force rust-api-fichiers\.dockerignore rust-api\
```

### ب. التجربة محلياً
⚠️ **لا تشغّل أبداً `laravel migrate` داخل `rust-api` على قاعدة الإنتاج.** هيكل القاعدة تديره Laravel PHP وحدها، وخدمة Rust تقرأ فقط.

في `rust-api\.env` ضع رابط **قاعدة للتجربة** (مثلاً branch على Neon، أو نسخة محلية):
```env
DATABASE_URL=postgres://user:pass@host:5432/db
```
ثم:
```powershell
cd rust-api
cargo run --release
# في نافذة أخرى:
curl "http://127.0.0.1:8000/api/books?per_page=3"
curl -H "Accept-Language: ar" http://127.0.0.1:8000/api/categories
```
إذا ظهر خطأ ترجمة (compile)، انسخه لي: Laravel Rust جديد جداً، وقد يختلف اسم دالة صغيرة عن التوثيق.

### ج. النشر على Railway
1. **+ New → GitHub Repo** (نفس المستودع) → **Settings → Root Directory** = `rust-api`
2. **Variables**:
   ```
   APP_KEY=        (انسخه من rust-api\.env)
   APP_URL=https://<نطاق الخدمة>.up.railway.app
   DATABASE_URL=${{Postgres.DATABASE_URL}}
   DB_MAX_CONNECTIONS=5
   ```
3. **Settings → Networking → Generate Domain**

الواجهة (Next.js) **لا تتغير**: تبقى تستعمل PHP. خدمة Rust هنا للقياس فقط. إذا أعجبتك النتائج، نوجّه لاحقاً هذه المسارات الثلاثة فقط إلى Rust.

---

## 3. القياس
```bash
# Git Bash، مرة واحدة: winget install hatoo.oha
./scripts/benchmark.sh https://bibliotheque-al-hudaiki-production.up.railway.app https://<rust>.up.railway.app
```
الجزء الأول يتحقق أن الخدمتين تعيدان **نفس JSON**. الجزء الثاني يعطي Requests/sec والزمن (p50 / p99) لكل مسار.
شغّله في وقت لا يستعمل فيه القرّاء الموقع.

---

## 4. ملاحظات صريحة
- **أكبر ربح غالباً ليس Rust**: OPcache + الكاش + قاعدة قريبة (Railway بدل Neon) يعطون فرقاً كبيراً. Rust يربح أكثر عندما يكون الضغط كبيراً (عدد كبير من الزوار في نفس الوقت).
- خدمة Rust تبني JSON داخل PostgreSQL (طلب واحد لكل مسار). الحقل `links` في الترقيم (pagination) غير موجود في نسخة Rust. إذا كانت الواجهة تستعمله، أضيفه.
- Laravel Rust ما زال **beta**: لا تنقل المصادقة (2FA، Sanctum) ولا الكتابة إليه الآن.
