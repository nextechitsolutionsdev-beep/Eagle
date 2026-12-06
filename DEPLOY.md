# رفع Eagle على Dokploy

السيستم بيترفع كـ **2 خدمات** في Dokploy:
1. **داتابيز MariaDB**: فيها البيانات.
2. **تطبيق (Application)**: كونتينر صغير جداً (nginx + PHP) بيتبني من الـ `Dockerfile` اللي في الريبو.

Dokploy هو اللي بيعمل الدومين والـ HTTPS لوحده.
والجداول **بتتعمل لوحدها** أول ما التطبيق يشتغل، فمش محتاج تدخل على الداتابيز ولا تشغّل SQL.

| | الستيجنج (للتجربة) | البرودكشن (الحقيقي) |
|---|---|---|
| البرانش | `staging` | `main` |
| اسم الداتابيز | `eagle_staging` | `eagle` |

كل واحد ليه **داتابيز لوحده**، عشان التجربة عمرها ما تلمس البيانات الحقيقية.

---

## 1. اعمل Project
في Dokploy: **Projects → Create Project** → سمّيه `eagle`.

## 2. الداتابيز
جوه الـ Project: **Create Service → Database → MariaDB**

| الخانة | القيمة |
|---|---|
| Name | `eagle-staging-db` |
| Database Name | `eagle_staging` |
| Database User | `eagle` |
| Database Password | اعمل **Generate** أو اكتب باسورد قوي |
| Root Password | Generate |

اضغط **Create**، وبعدين **Deploy**.
بعد ما تشتغل، افتح تاب **General** وانسخ **Internal Host**. ده الاسم اللي التطبيق هيكلم بيه الداتابيز من جوه السيرفر، وشكله حاجة زي `eagle-eaglestagingdb-xxxxxx`.

> ما تفتحش **External Port** للداتابيز. محدش محتاج يوصلها من بره السيرفر.

## 3. التطبيق
جوه نفس الـ Project: **Create Service → Application** → سمّيه `eagle-staging`.

### Source (تاب General)
| الخانة | القيمة |
|---|---|
| Provider | **Git** (أو GitHub لو مربوط) |
| Repository URL | `https://github.com/nextechitsolutionsdev-beep/Eagle.git` |
| Branch | `staging` |
| Build Path | `/` |

اضغط **Save**.

### Build Type
اختار **Dockerfile**، وخلي Docker File = `Dockerfile` و Docker Context Path = `.`

### Environment (تاب Environment)
الصق ده، وغيّر أول سطر وآخر سطر:
```
EAGLE_DB_HOST=الـ-Internal-Host-من-خطوة-2
EAGLE_DB_PORT=3306
EAGLE_DB_NAME=eagle_staging
EAGLE_DB_USER=eagle
EAGLE_DB_PASS=باسورد-الداتابيز-من-خطوة-2
```
**Save**.

#### إيميل استرجاع باسورد الأدمن (اختياري بس مهم)
عشان زرار **"نسيت الباسورد؟"** يبعت كود على إيميل الأدمن، زوّد السطور دي في نفس الـ Environment:
```
EAGLE_SMTP_HOST=smtp.gmail.com
EAGLE_SMTP_PORT=465
EAGLE_SMTP_USER=الجيميل-اللي-هيبعت-منه@gmail.com
EAGLE_SMTP_PASS=App-Password-من-جوجل
EAGLE_SMTP_NAME=Eagle
```
- **`EAGLE_SMTP_PASS` مش باسورد الجيميل العادي.** ده **App Password** من جوجل:
  1. ادخل على حساب الجيميل اللي هيبعت → **Manage your Google Account → Security**.
  2. شغّل **2-Step Verification** لو مش شغال.
  3. ادخل على **App passwords** (أو دوّر عليها في خانة البحث فوق) → اكتب اسم زي `Eagle` → **Create**.
  4. جوجل هيديك 16 حرف. حطهم في `EAGLE_SMTP_PASS` (من غير مسافات).
- يُفضّل تعمل جيميل مخصوص للسيستم يبعت منه (مش الإيميل الشخصي).
- بعد الحفظ اضغط **Deploy** تاني.
- بعد ما تعمل حساب المالك: من القايمة → **⚙️ الإعدادات** → **📧 إيميل استرجاع الباسورد** → اكتب إيميل الأدمن وباسورده → هيوصله كود → يكتبه → كده اتربط.
- لو ما حطيتش السطور دي، السيستم شغال عادي، بس "نسيت الباسورد؟" هيقول إن الإيميل مش متظبط.

### الدومين (تاب Domains)
**Add Domain**:
- **Host:** اضغط زرار **Generate** عشان Dokploy يديك دومين مؤقت مجاني (`...traefik.me`)، أو اكتب ساب دومين بتاعك.
- **Container Port:** `80`
- **HTTPS:** شغّله لو دومين حقيقي، واختار Let's Encrypt. دومين `traefik.me` بيشتغل على HTTP عادي.

### Deploy
اضغط **Deploy**، وتابع تاب **Logs / Deployments**. لما تشوف السطر ده يبقى كله تمام:
```
migrate: database ready
```

## 4. أول تشغيل
افتح الدومين **على طول** واعمل حساب المالك. لحد ما تعمله، أي حد يفتح اللينك يقدر يعمله هو.

## 5. تحديث الستيجنج بعد كده
أي push على برانش `staging` → ادخل على التطبيق في Dokploy واضغط **Deploy**.
ولو عايز ده يحصل لوحده: فعّل **Autodeploy** وحط الـ Webhook URL اللي Dokploy بيديهولك في إعدادات الريبو على GitHub (Settings → Webhooks).

## 6. البرودكشن (بعد ما الستيجنج يتجرب)
نفس الخطوات 2 و 3 بالظبط، بس:
- الداتابيز: `eagle-db` واسم الداتابيز `eagle`.
- التطبيق: `eagle-prod`، والبرانش `main`.
- الـ Environment: `EAGLE_DB_NAME=eagle`، والـ Host والباسورد بتوع داتابيز البرودكشن.
- الدومين: الدومين الحقيقي، و HTTPS شغال.

## الاستهلاك المتوقع
- **التطبيق:** حوالي 10 لـ 15MB رامات وهو مش شغال. PHP بيقوم بس لما ييجي طلب، وبيقفل بعد 10 ثواني.
- **MariaDB:** حوالي 80 لـ 150MB.
- **الصفحة المفتوحة:** طلب صغير كل 10 ثواني، بس والصفحة قدامك على الشاشة.
- **الباك أب اليومي:** بيتعمل لوحده جوه الداتابيز مع أول فتح بعد 3 الفجر. وكمان تقدر تفعّل **Backups** من صفحة الداتابيز في Dokploy عشان تاخد نسخة لبره السيرفر (S3).

## لو حصلت مشكلة (تاب Logs في التطبيق)
| الرسالة | السبب |
|---|---|
| `migrate: waiting for database` متكررة وبعدين `not reachable` | الـ `EAGLE_DB_HOST` غلط، أو الداتابيز مش شغالة |
| `Access denied` | اليوزر أو الباسورد غلط في الـ Environment |
| `EAGLE_DB_NAME is not set` | الـ Environment ما اتحفظش. احفظه واعمل Deploy تاني |
| الصفحة بتقول "مفيش اتصال بالسيرفر" | افتح الـ Logs وشوف آخر error |
| "مقدرناش نبعت الإيميل" | الـ `EAGLE_SMTP_USER` أو الـ App Password غلط، أو السيرفر قافل البورت 465 (جرّب `EAGLE_SMTP_PORT=587`) |

## لو حد نسي الباسورد
- **يوزر عادي:** الأدمن يدخل على صفحة المستخدمين ويعمله باسورد جديد.
- **الأدمن:** من شاشة الدخول → **"نسيت الباسورد؟"** → يوصله كود على الإيميل اللي ربطه → يكتب الكود وباسورد جديد.
- **آخر حل (لو مفيش إيميل مربوط):** في Dokploy افتح التطبيق → تاب **Terminal** (أو Docker → Terminal) → اكتب:
  ```
  php /app/public/api.php reset-password اسم-اليوزر باسورد-جديد
  ```
