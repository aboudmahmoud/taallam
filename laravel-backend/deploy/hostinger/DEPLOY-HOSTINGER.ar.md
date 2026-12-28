# نشر تعلّم (Laravel) على استضافة Hostinger المشتركة

الدليل ده لخطة Unlimited Web (استضافة مشتركة: من غير root، ومن غير Redis، ومن غير برامج شغالة على طول).
موقع مكانزا الموجود مش هيتلمس: كل حاجة هتتعمل في مجلدات جديدة.

أي حاجة مكتوب جنبها **(تأكد منها)** معناها إنها خاصة بـ Hostinger، وماقدرتش أتأكد منها من هنا، فشوفها بنفسك على الاستضافة.

---

## الفكرة باختصار

```
~/domains/makanza.net/
├── public_html/                 ← مكانزا (زي ما هو)
│   └── taallam/                 ← مجلد الدومين الفرعي taallam.makanza.net
│       ├── index.html, assets/  ← الواجهة (web) بعد البناء
│       ├── .htaccess            ← من deploy/hostinger/web/
│       └── laravel.php          ← من deploy/hostinger/web/ (بيوصّل /api للباك إند)
└── taallam/                     ← نسخة git من المشروع كله (برّه public_html)
    └── laravel-backend/         ← الباك إند، وملف .env، والملفات المرفوعة (data/files)
```

**ليه الواجهة والـ API على نفس الدومين الفرعي؟**
تطبيق الويب بينادي الـ API على نفس العنوان اللي هو مفتوح منه (`window.location.origin` في `web/apps/portal/src/api/client.ts`).
لو حطينا الـ API على دومين فرعي تاني، صفحة الويب مش هتلاقيه من غير ما نغيّر كود الواجهة.
علشان كده الدومين الفرعي بتاع الواجهة هو نفسه اللي بيرد على `/api/...`: ملف `.htaccess` بيبعت أي طلب يبدأ بـ `/api` لملف `laravel.php`، وده بيشغّل Laravel من مكانه برّه `public_html`.
بالطريقة دي الكود وملف `.env` عمرهم ما يبقوا ظاهرين على النت.

تطبيقات الموبايل بتاخد عنوان السيرفر من الإعدادات وقت البناء (`api_base_url`)، فحط لها نفس العنوان: `https://taallam.makanza.net`.

في الدليل ده اسم الدومين الفرعي هو `taallam.makanza.net`. لو اخترت اسم تاني غيّره في كل مكان، وفي `.env`.

---

## 0) قبل ما تبدأ

1. **الكود لازم يكون على GitHub:** الفرع `mohamed-gamal` لسه مااترفعش (push). ارفعه أو ادمجه في الفرع اللي هتنشر منه.
2. **فعّل SSH:** من hPanel ← Advanced ← SSH Access. خد الأمر اللي بيظهر هناك (`ssh -p 65002 u123456789@...`) **(تأكد منها: البورت واسم المستخدم)**.
3. **ابني الواجهة على جهازك:**
   ```bash
   cd web && npm ci && npm run build
   ```
   الناتج هيبقى في `web/apps/portal/dist/`.

---

## 1) اتأكد إن الاستضافة مناسبة (مهم جداً)

ادخل SSH ونفّذ:

```bash
php -v                          # لازم 8.3 أو أحدث
which php composer git          # احفظ مسار php، هتحتاجه في الـ Cron
php -m | grep -Ei '^(sodium|pdo_mysql|mbstring|fileinfo|openssl|zip|xmlreader)$'
```

* **نسخة PHP:** النظام بيشتغل على **PHP 8.3 أو أحدث**. الـ 8.3 اللي على Hostinger عندك كفاية، ومش محتاج تغيّر حاجة في hPanel، فمكانزا مش هيتأثر.
* **الإضافات:** لازم السبعة يظهروا: sodium وpdo_mysql وmbstring وfileinfo وopenssl وzip وxmlreader. (zip وxmlreader محتاجينهم لاستيراد وتصدير ملفات Word وExcel.) لو حاجة ناقصة فعّلها من hPanel ← Advanced ← PHP Configuration ← PHP Extensions.
* **نوع قاعدة البيانات:** افتح phpMyAdmin ونفّذ `SELECT VERSION();`.
  * **MySQL 8** أو **MariaDB 11.4.5 أو أحدث**: الاتنين شغالين.
  * لو MariaDB أقدم من 11.4.5: قولي قبل ما تكمّل، لأن ترتيب الحروف `utf8mb4_0900_ai_ci` مش موجود فيها.

---

## 2) الدومين الفرعي

من hPanel ← Domains ← Subdomains اعمل `taallam` على `makanza.net`.
هيتعمل مجلد `public_html/taallam` **(تأكد منها: اسم المجلد اللي Hostinger بيعمله)**.

---

## 3) قاعدة البيانات

من hPanel ← Databases ← MySQL Databases اعمل قاعدة جديدة ومستخدم ليها، وخلّي الصلاحيات كاملة (All privileges).
احفظ الاسم والمستخدم والباسورد علشان هتحتاجهم في `.env`. Hostinger بيحط قبلهم بادئة زي `u123456789_`.

---

## 4) نزّل الكود على الاستضافة (برّه public_html)

الريبو خاص، فمحتاج مفتاح للقراءة بس (Deploy key):

```bash
ssh-keygen -t ed25519 -C "hostinger-taallam" -f ~/.ssh/taallam_deploy -N ""
cat ~/.ssh/taallam_deploy.pub
```

انسخ المفتاح وحطه في GitHub ← الريبو ← Settings ← Deploy keys ← Add (من غير Allow write access).
وبعدين:

```bash
cat >> ~/.ssh/config <<'EOF'
Host github-taallam
    HostName github.com
    User git
    IdentityFile ~/.ssh/taallam_deploy
EOF
cd ~/domains/makanza.net
git clone -b mohamed-gamal git@github-taallam:aboudmahmoud/taallam.git taallam
```

---

## 5) ملف .env والمفاتيح

```bash
cd ~/domains/makanza.net/taallam/laravel-backend
cp deploy/hostinger/.env.production.example .env
chmod 600 .env
nano .env
```

املا كل حاجة بين `<...>`: بيانات قاعدة البيانات، والدومين الفرعي، واسم وتليفون أول مشغّل للمنصة.
أي قيمة فيها مسافة (زي اسم عربي) لازم تتحط بين علامتين `"..."`، وإلا Laravel مش هيقدر يقرا الملف.

**عن الـ triggers:** قاعدة بيانات Hostinger فيها binary log، ومستخدم الاستضافة المشتركة مايقدرش يعمل triggers (خطأ 1419).
الـ migrations بتحاول تعملها، ولو القاعدة رفضت بتعدّيها، والتطبيق نفسه بيعمل شغلها. ده بيحصل لوحده (`TAALLAM_DB_TRIGGERS=auto`)، ومش محتاج تغيّر حاجة في `.env`.

**المفاتيح:** اعملها على الاستضافة نفسها، وماتبعتهاش في شات أو إيميل.

```bash
composer install --no-dev --optimize-autoloader   # مرة واحدة علشان أوامر artisan تشتغل
php artisan identity:generate-jwk             # سطر JSON: حطه في TAALLAM_JWT_JWK بين علامتين '...'
openssl rand -base64 32                        # حطه في TAALLAM_FIELD_KEY
```

> ⚠️ **TAALLAM_FIELD_KEY** هو المفتاح اللي بيشفّر بيانات زي الرقم القومي. لو ضاع، البيانات دي مش هتتقري تاني.
> احفظ نسخة منه في مكان آمن (مدير باسوردات) غير الاستضافة.

`APP_KEY` هيتعمل لوحده في الخطوة الجاية.

---

## 6) أول تشغيل

```bash
cd ~/domains/makanza.net/taallam/laravel-backend
NO_PULL=1 bash deploy/hostinger/deploy.sh
```

**ليه `--no-dev`؟** المشروع فيه أدوات للاختبارات والتطوير (Pest وphpstan وغيرهم) مش محتاجينها على السيرفر.
`--no-dev` بيتخطاها، فالتركيب بيبقى أسرع وأصغر، وكمان بتختفي رسايل `does not comply with psr-4` اللي بتطلع عن ملفات الاختبارات.

السكربت ده بيعمل كل اللي محتاجه بالترتيب، وتقدر تشغّله أكتر من مرة من غير مشاكل:

1. يتأكد من PHP 8.3 أو أحدث، والإضافات، وملف `.env`.
2. يقفل الموقع للصيانة، لو كان متنصّب قبل كده.
3. يسحب الكود (إلا لو كتبت `NO_PULL=1`).
4. يشغّل `composer install --no-dev`.
5. يجهّز المجلدات وصلاحياتها.
6. يعمل `APP_KEY` لو مش موجود، ويتأكد إن المفتاحين اتملوا.
7. يشغّل `migrate --force` و`platform:bootstrap` (بيعمل حساب المنصة أول مرة بس).
8. يعمل الكاش، ويعيد تشغيل الطوابير، ويفتح الموقع.

**لو الـ migrate فشل وقال `TAALLAM_DB_TRIGGERS=auto`:** يبقى السطر ده مكتوب `true` في `.env`. خليه `auto` أو امسحه، وبعدين اتبع الجزء اللي جاي.

---

### لو الـ migrate وقف في النص

لو `deploy.sh` وقف وهو بيعمل الـ migrations، وقاعدة البيانات لسه **فاضية** (مفيش مستخدمين ولا مدارس)، امسح كل الجداول وابدأ من الأول.
`db:wipe` بيمسح الجداول، والـ triggers بتتمسح معاها. (أو امسح القاعدة من hPanel واعمل واحدة جديدة، وحدّث `DB_*` في `.env`.)

```bash
cd ~/domains/makanza.net/taallam/laravel-backend
git pull
php artisan db:wipe --force
NO_PULL=1 bash deploy/hostinger/deploy.sh
```

> ⚠️ `db:wipe` بيمسح **كل** الجداول اللي في القاعدة المكتوبة في `.env`. ماتستخدموش أبداً بعد ما يبقى فيه بيانات حقيقية،
> وماتستخدموش لو `.env` بيشاور على قاعدة بيانات تانية زي قاعدة مكانزا.

### لو `composer install` وقف في النص

لو اتقفل الاتصال أو ظهر خطأ وهو شغال، امسح مجلد `vendor` واعمله تاني، بعد ما تسحب آخر نسخة من الكود:

```bash
cd ~/domains/makanza.net/taallam/laravel-backend
git pull
rm -rf vendor
composer install --no-dev --optimize-autoloader
```

لو ظهرت رسالة `Your Composer dependencies require a PHP version ">= 8.4.0"`، يبقى الكود اللي عندك قديم: اعمل `git pull` وجرّب تاني.

---

## 7) ملفات الواجهة والربط بالـ API

ارفع على `public_html/taallam/` (بالـ File Manager أو `scp`):

1. **محتوى** `web/apps/portal/dist/`: يعني `index.html` و`assets/`، مش المجلد نفسه.
2. الملفين `deploy/hostinger/web/.htaccess` و`deploy/hostinger/web/laravel.php`. تقدر تنسخهم من الاستضافة نفسها:
   ```bash
   cp ~/domains/makanza.net/taallam/laravel-backend/deploy/hostinger/web/{.htaccess,laravel.php} ~/domains/makanza.net/public_html/taallam/
   ```

`laravel.php` بيدوّر على الباك إند في `~/domains/makanza.net/taallam/laravel-backend`. لو نزّلت الكود في مكان تاني، عدّل السطر `$backend` جوه الملف.

**اتأكد إنه شغال:**

```bash
curl -s https://taallam.makanza.net/.well-known/jwks.json        # لازم يرجع {"keys":[...]}
curl -s -o /dev/null -w '%{http_code}\n' https://taallam.makanza.net/api/v1/users   # لازم 401
curl -s -o /dev/null -w '%{http_code}\n' https://taallam.makanza.net/.env           # لازم 403 أو 404
```

---

## 8) المهام المجدولة والطوابير (Cron Jobs)

من hPanel ← Advanced ← Cron Jobs ← Custom، ضيف مهمتين كل دقيقة (`* * * * *`).
غيّر `u123456789` للي عندك، وحط مسار php اللي طلع من `which php` مكان `/usr/bin/php` **(تأكد منها)**:

```
cd /home/u123456789/domains/makanza.net/taallam/laravel-backend && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```
```
cd /home/u123456789/domains/makanza.net/taallam/laravel-backend && /usr/bin/php artisan queue:work --queue=outbox,default --stop-when-empty --max-time=55 >> /dev/null 2>&1
```

* **الأولى** بتشغّل كل المهام المجدولة: توصيل الأحداث كل ثانية، والإشعارات، والتسليم التلقائي للامتحانات، وتقارير الحضانة، والمهام اليومية للحسابات.
  المهام اللي بتتكرر أقل من دقيقة بتخلّي العملية دي شغالة طول الدقيقة، وده طبيعي.
* **التانية** بتنفّذ الشغل اللي في الطابور: الاستيراد، والتقارير الطويلة، وتوصيل الأحداث للموديولات. وبتقفل نفسها لما يخلص الشغل أو بعد 55 ثانية.
  **ماتشيلش `--queue=outbox,default`:** الأحداث بين الموديولات ليها طابور اسمه `outbox`، ومن غيره مثلاً حساب أول مشغّل مش هيتعمل.
* **(تأكد منها):** إن Hostinger مش بيقفل العمليات اللي بتطوّل دقيقة، وإن عدد العمليات المسموح بيه كفاية. بعد ساعة من التشغيل افتح `storage/logs` واتأكد إن مفيش أخطاء.

---

## 9) SSL

Hostinger بيفعّل SSL مجاني لوحده على الدومين الفرعي (hPanel ← Security ← SSL) **(تأكد منها: إنه اتفعّل على taallam.makanza.net)**.
بعدها فعّل Force HTTPS.

---

## 10) أول دخول

`platform:bootstrap` بيعمل مؤسسة المنصة (الكود `taallam-platform`)، وأول مشغّل بالتليفون اللي كتبته في `.env`.
حساب المشغّل بيتعمل عن طريق الطابور، فاستنى دقيقة أو اتنين بعد ما الـ Cron يشتغل (خطوة 8).
الدخول بيكون بكود على التليفون، بس لسه مفيش مزوّد SMS.
علشان كده `.env` فيه `TAALLAM_NOTIFICATION_SMS=log`، فالكود بيتكتب في ملف اللوج بدل ما يتبعت رسالة:

```bash
grep '\[sms\]' ~/domains/makanza.net/taallam/laravel-backend/storage/logs/laravel-$(date +%F).log | tail -1
```

> ⚠️ أي حد يقدر يقرا ملفات اللوج يقدر يدخل بالكود ده. على الاستضافة دي أنت بس اللي تقدر تقراها، بس أول ما تختار مزوّد SMS لازم نشيل السطر ده.
> وكمان، من غير SMS أولياء الأمور والطلاب مش هيستلموا أكواد الدخول. الدخول بالباسورد شغال.

**لو الكود مش ظاهر في اللوج:**
- غالباً الحساب لسه ما اتعملش. النظام مابيبعتش كود لرقم مش متسجّل، ومابيقولش كده.
- اتأكد إن `TAALLAM_PLATFORM_OPERATORPHONE` في `.env`، وشغّل الطابور مرة بإيدك:

```bash
php artisan config:clear
php artisan platform:bootstrap
php artisan outbox:relay
php artisan queue:work --queue=outbox,default --stop-when-empty
php artisan config:cache
grep -h '\[sms\]' storage/logs/*.log | tail -3
```

**لو حساب المشغّل مش موجود** (أمر الباسورد بيقول `No account in this institution`):
الحساب بيتعمل عن طريق الطابور. لو الـ Cron لسه مش متظبط، أو الشغلانة فشلت، اعمله على طول بالأمر ده:

```bash
php artisan platform:ensure-operator --phone=01012345678 --name="اسمك"
```

- لو الحساب موجود، مش هيغيّر فيه حاجة. فتقدر تشغّله أكتر من مرة من غير مشكلة.
- لو مكتبتش `--phone`، هياخد الرقم من `TAALLAM_PLATFORM_OPERATORPHONE`.

**الدخول بباسورد بدل الكود:**
اعمل باسورد لأي حساب بالتليفون بتاعه من SSH:

```bash
php artisan identity:set-password taallam-platform 01012345678
```

- الأمر بيسألك عن الباسورد مرتين، ومش بيظهر وإنت بتكتبه. لازم يكون 10 حروف على الأقل.
- لو الشاشة مش بتقدر تخبّي الكتابة (ده بيحصل على Hostinger)، الأمر مش هيسأل، وهيطبعلك سطر تنسخه.
  السطر ده بيسأل بـ `read -s` بتاع bash، اللي بيخبّي الكتابة، وبعدين يبعت الباسورد للأمر بـ `--stdin`:

```bash
read -rsp 'Password: ' P; echo; read -rsp 'Again: ' Q; echo; [ "$P" = "$Q" ] && printf '%s\n' "$P" | php artisan identity:set-password taallam-platform 01012345678 --stdin; unset P Q
```

- لو ظهرلك `asSystem is not allowed`، شغّل `php artisan config:cache` الأول. الإعدادات القديمة لسه متخزّنة من قبل الـ pull.
- بعدها في صفحة الدخول اختار «باسورد»، واكتب كود المؤسسة والتليفون والباسورد.
- ينفع لأي مؤسسة: اكتب كود المدرسة بدل `taallam-platform`.
- كل استخدام للأمر بيتسجّل في سجل المراجعة (audit).

---

## 11) التحديث بعد كده

```bash
cd ~/domains/makanza.net/taallam/laravel-backend
bash deploy/hostinger/deploy.sh
```

استخدم `deploy.sh` بدل `git pull` لوحده. هو اللي بيحدّث الكاش (`config:cache`)، ومن غيره الإعدادات الجديدة مش هتشتغل.

لو الواجهة اتغيّرت، ابنيها تاني على جهازك وارفع محتوى `dist/` مكان القديم.
ماتمسحش `.htaccess` و`laravel.php`.

---

## 12) النسخ الاحتياطي

Hostinger بياخد نسخ احتياطية للاستضافة **(تأكد منها: كل قد إيه، وإنها بتشمل قواعد البيانات)**.
بالإضافة لكده، خد نسخة بنفسك **قبل كل تحديث**:

```bash
mkdir -p ~/backups && cd ~/domains/makanza.net/taallam/laravel-backend
mysqldump --single-transaction --routines --triggers -h localhost -u <user> -p <database> | gzip > ~/backups/taallam-$(date +%F-%H%M).sql.gz
tar czf ~/backups/taallam-files-$(date +%F).tgz data/files .env
```

`data/files` فيها الملفات اللي المستخدمين رفعوها، و`.env` فيه المفاتيح.
نزّل نسخة من `~/backups` على جهازك كل فترة.

---

## 13) الرجوع لنسخة قديمة (Rollback)

```bash
cd ~/domains/makanza.net/taallam/laravel-backend
git log --oneline -5                       # اختار النسخة اللي كانت شغالة
git checkout <commit>
NO_PULL=1 bash deploy/hostinger/deploy.sh
```

لو التحديث كان فيه migrations جديدة، ارجع كمان لنسخة قاعدة البيانات اللي خدتها قبل التحديث:
`gunzip < ~/backups/<file>.sql.gz | mysql -u <user> -p <database>`.
بعد ما تحل المشكلة، ارجع للفرع بـ `git checkout mohamed-gamal`.

---

## حدود الاستضافة المشتركة (اتراجعت على الكود)

1. **الشات اللحظي مش هيشتغل.**
   الرسايل اللحظية بتحتاج سيرفر WebSocket شغال على طول (`php artisan realtime:serve`)، والاستضافة المشتركة مش بتسمح بده.
   الشات نفسه شغال: الويب بيبعت الرسالة عن طريق الـ API العادي لما مايلاقيش الاتصال اللحظي (`ChatPage.tsx`).
   اللي مش هيشتغل: وصول الرسايل الجديدة في نفس اللحظة، و"بيكتب الآن"، وحالة الاتصال. الرسايل الجديدة هتظهر لما الصفحة تتحدّث أو ترجع لها.
   الحلول (قرار ليك):
   * (أ) سيرفر VPS صغير للشات اللحظي بس، في الوقت المناسب، وده من غير أي تغيير في التطبيقات.
   * (ب) خدمة زي Pusher، بس دي محتاجة تغيير في الويب والموبايل، وده بيخالف قاعدة إن التطبيقات ماتتغيرش.
2. **طباعة الـ PDF مش هتشتغل لوحدها.**
   الشهادات والتقارير والإيصالات بتتعمل PDF بـ Gotenberg أو Chromium.
   Gotenberg محتاج Docker، وChromium محتاج مكتبات نظام مش موجودة على الاستضافة المشتركة، ومش عملي تنزّله هناك.
   من غيرهم الطباعة بترجع `renderer-unavailable`، وباقي النظام شغال عادي.
   الحل: Gotenberg على أي سيرفر تاني (حتى نفس الـ VPS بتاع الشات)، وتحط عنوانه في `TAALLAM_DOCUMENTS_GOTENBERGURL`.
3. **الملفات المرفوعة مش بتتفحص من الفيروسات**، لأن ClamAV مش موجود. الملفات بتتقبل عادي، وده نفس السلوك لما الفاحص مش متضبط.
4. **الشغل في الخلفية ممكن يتأخر لحد دقيقة**، لأن الطابور بيشتغل من الـ Cron كل دقيقة. ده بيشمل الاستيراد، والإشعارات اللي بتتبعت بعد الأحداث، وتوصيل الأحداث بين الموديولات.
5. **إعدادات سيرفر قاعدة البيانات مش هتتغير.**
   مش هنقدر نغيّر `innodb_ft_min_token_size` (الافتراضي 3) أو المنطقة الزمنية للسيرفر.
   * **التوقيت والترتيب:** المنطقة الزمنية ومستوى العزل والـ sql_mode بيتظبطوا لكل اتصال من `config/database.php`، فمفيش مشكلة.
   * **البحث:** الكلمات اللي أقل من 3 حروف بتتلاقى برضه، لأن الفهرس بيستخدم بس لتضييق البحث، والمطابقة النهائية بتتعمل بـ LIKE.
     الفرق الوحيد إن البحث بكلمة قصيرة لوحدها هيبقى أبطأ شوية مع البيانات الكبيرة.
   * **تنبيه:** أي كلمة بتظهر في الفهرس بعد الحفظ (commit) بس، وده طبيعي في التشغيل الحقيقي.
6. **مفيش SMS ولا إيميل ولا دفع أونلاين** لحد ما تعمل حسابات عند المزوّدين وتحط مفاتيحهم في `.env`:
   * الأكواد بتتكتب في اللوج (بند 10).
   * الإيميلات بتتكتب في اللوج (`MAIL_MAILER=log`).
   * Paymob وFawry فاضيين.
7. **مفيش triggers في قاعدة البيانات** (بند 5 في الخطوات). التطبيق بيعمل شغلها:
   رقم التزامن للجداول اللي بتشتغل أوفلاين، ودليل أرقام التليفون لتسجيل الدخول، ومنع تعديل درجة اتنشرت من غير طلب تعديل.
   الفرق الوحيد: الحماية دي بتمنع التعديل اللي بيعدّي على التطبيق بس، مش تعديل حد بيكتب SQL بإيده في phpMyAdmin.
   وسجل المراجعة (audit) التطبيق مابيعدّلش فيه أصلاً، بس من غير trigger مفيش حاجة تمنع تعديله يدوياً.
8. **حجم الملفات المرفوعة** محدود بإعدادات PHP على الاستضافة (`upload_max_filesize` و`post_max_size`) **(تأكد منها: جرّب ترفع ملف كبير)**.

---

## حاجات لازم تتأكد منها بنفسك

- [ ] قاعدة البيانات **MySQL 8** أو **MariaDB 11.4.5+** (`SELECT VERSION();`).
- [ ] `php -v` بيقول 8.3 أو أحدث، والإضافات موجودة: sodium وpdo_mysql وmbstring وfileinfo وopenssl وzip وxmlreader.
- [ ] مسار php في الـ Cron هو نفس اللي طلع من `which php`.
- [ ] اسم مجلد الدومين الفرعي اللي Hostinger عمله.
- [ ] الـ migrate عدّى للآخر (لو فيه سطر `Database triggers skipped` في اللوج، ده طبيعي على Hostinger).
- [ ] الـ Cron بيشتغل، ومفيش أخطاء في `storage/logs` بعد ساعة.
- [ ] SSL مفعّل على الدومين الفرعي.
- [ ] الثلاث أوامر `curl` في خطوة 7 رجعت النتايج المتوقعة.
- [ ] النسخ الاحتياطي التلقائي بتاع Hostinger بيشمل قاعدة البيانات.
