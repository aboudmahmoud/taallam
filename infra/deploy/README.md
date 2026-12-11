<div dir="rtl">

# تشغيل تعلّم على خادم واحد

هذا المجلد يشغّل النظام كاملًا في وضع الإنتاج على خادم Linux واحد: مدخل HTTPS وتطبيق الويب (Caddy)، والـAPI، وPostgreSQL، وطباعة PDF (Gotenberg)، وفحص الفيروسات (ClamAV)، ونسخ احتياطي يومي مشفّر.

## المطلوب

- خادم Linux بـ4 أنوية و8 جيجابايت ذاكرة، وعليه Docker مع Compose، و`openssl`.
- قرص مشفّر (LUKS أو تشفير مزود الاستضافة): التطبيق يشفّر الملفات والحقول الحساسة، وبقية قاعدة البيانات يحميها تشفير القرص.
- نطاق يشير إلى الخادم، والمنفذان 80 و443 مفتوحان. شهادة HTTPS تُصدر وتُجدَّد تلقائيًا.
- مزود رسائل SMS لم يُربط بعد، ورموز الدخول تصل عبره. للتجربة فقط: `TAALLAM_NOTIFICATION_SMS=log` يكتب الرموز في سجل الخادم. من يقرأ السجل عندها يدخل بأي حساب، فلا تستخدمه مع بيانات حقيقية.

## أول تشغيل

```bash
cd infra/deploy
sh init-env.sh school.example.com +201000000000   # النطاق، ورقم أول مشغّل للمنصة
docker compose up -d --build
sh smoke-test.sh https://school.example.com
```

`init-env.sh` يكتب ملف `.env` بأسرار جديدة، ولا يستبدل ملفًا موجودًا. **احفظ نسخة منه في مكان آمن بعيدًا عن النسخ الاحتياطية**: دون `TAALLAM_FIELD_KEY` لا تُقرأ الملفات والحقول المشفّرة حتى بعد استعادة النسخة.

يدخل مشغّل المنصة برمز المؤسسة `taallam-platform` ورقم هاتفه، ثم ينشئ المؤسسات.

## النسخ الاحتياطي

لا تُؤخذ أي نسخة قبل ضبط المفتاح. على جهازك أنت، لا على الخادم:

```bash
age-keygen -o taallam-backup.key
```

ضع السطر الذي يبدأ بـ`age1` في `TAALLAM_BACKUP_RECIPIENT` داخل `.env`، واحتفظ بالملف خارج الخادم، ثم:

```bash
docker compose up -d backup
docker compose exec backup backup.sh now     # نسخة الآن؛ وبعدها كل يوم تلقائيًا
```

النسخ في `infra/deploy/backups` وتُحذف بعد 14 يومًا (`TAALLAM_BACKUP_DAYS`). **انقلها إلى مكان آخر بانتظام**، فهي على قرص الخادم نفسه. تظهر الخدمة `unhealthy` في `docker compose ps` إذا مر أكثر من 26 ساعة دون نسخة.

## الاستعادة

للتأكد من سلامة نسخة دون لمس البيانات الحالية:

```bash
docker compose run --rm -T --entrypoint restore.sh backup db-20261211-004849.dump.age taallam_check < taallam-backup.key
```

على خادم جديد، ضع ملف `.env` المحفوظ ومجلد `backups`، ثم:

```bash
docker compose up -d postgres
docker compose run --rm -T --entrypoint restore.sh backup db-20261211-004849.dump.age < taallam-backup.key
docker compose run --rm -T --entrypoint restore.sh backup files-20261211-004849.tar.age < taallam-backup.key
docker compose up -d --build
```

لا تكتب الاستعادة فوق قاعدة بيانات أو ملفات موجودة.

## التحديث

```bash
docker compose exec backup backup.sh now
git pull
docker compose up -d --build
```

تُحدَّث قاعدة البيانات تلقائيًا عند بدء الـAPI. يتوقف النظام نحو دقيقة أثناء ذلك.

## ما لا تغطيه هذه الملفات

- خادم واحد فقط: لا يوجد بديل تلقائي إذا تعطل.
- المراقبة والتنبيهات: تعرض خدمة الـAPI مقاييسها داخل شبكة الحاويات في المسار `/actuator/prometheus`، ولا يجمعها شيء بعد.
- مكان الاستضافة: اختر مكانًا يوافق القانون 151 لسنة 2020.

يبني [GitHub](../../.github/workflows/deploy.yml) هذه الصور ويشغّلها ويأخذ نسخة احتياطية ويستعيدها عند كل تغيير فيها، عدا فاحص الفيروسات والشهادة العامة.

</div>
