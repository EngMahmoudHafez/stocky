# نشر التحديثات — العراقي | ELERAKY

الملف ده للتحديث العادي لنسخة شغالة. لو بتركّب نسخة جديدة من الصفر، اقرا [hostinger-iraqi-demo-deploy.md](hostinger-iraqi-demo-deploy.md).

## إزاي التحديث بيتجهز

كل ما الكود يتدمج في `main` على GitHub والاختبارات تنجح، workflow اسمه **release** بيبني نسختين جاهزين للرفع. مش محتاج تشغّل `npm` على جهازك ولا على الاستضافة:

| الطريقة | فيها إيه | تنفع لمين |
| --- | --- | --- |
| **فرع `deploy`** | الكود + ملفات الواجهة المبنية (`public/js`)، من غير `vendor` | الاستضافة اللي متوصلة بـ GitHub وفيها Composer |
| **ملف ZIP** | الكود + `vendor` + `public/js` | الاستضافة اللي بترفع لها ملفات |

الـ ZIP بتلاقيه في GitHub: **Actions ← release ← آخر تشغيل ← Artifacts**، واسمه `eleraky-<كود>.zip`، وبيفضل موجود ٣٠ يوم. تقدر كمان تشغّل الـ workflow بإيدك من نفس الصفحة (**Run workflow**).

## خطوات التحديث

كل الخطوات بيعملها سكريبت واحد بنفس الترتيب كل مرة:

١. نسخة احتياطية من قاعدة البيانات (`php artisan database:backup`).
٢. وضع الصيانة.
٣. الكود الجديد.
٤. `composer install` (في طريقة git بس).
٥. الترحيلات.
٦. الكاش (`route:cache` و`view:cache`).
٧. الموقع يرجع يشتغل.

**لو الترحيلات فشلت، الموقع بيفضل في وضع الصيانة والسكريبت بيقف.** ده مقصود: البيع على كود جداوله ناقصة بيبوّظ الفواتير. صلّح الخطأ وشغّل `php artisan migrate --force` وبعدها `php artisan up`، أو رجّع النسخة الاحتياطية اللي السكريبت لسه عاملها (في `storage/app/backups`).

### (أ) بفرع `deploy`

أول مرة بس، حوّل نسخة الاستضافة على فرع `deploy`:

```bash
cd ~/domains/teal-toad-150300.hostingersite.com/public_html
git status
git fetch origin deploy
git checkout -B deploy origin/deploy
```

قبل الأمر الأخير، بص على `git status`:

- لو فيه تعديلات في `bootstrap/cache/packages.php` أو `services.php`، رجّعهم بـ `git checkout -- bootstrap/cache`. الملفين دول Laravel بيبنيهم لوحده، وفرع `deploy` مش بيتتبّعهم.
- الصور اللي المحل غيّرها من البرنامج (زي `public/store_files/hero_image.jpg`) عادي تفضل متعدّلة، وgit هيسيبها زي ما هي.
- لو فيه أي ملف كود تاني متعدّل على السيرفر، اعرف مين عدّله وليه قبل ما تكمّل.

بعد كده، لو تحديث جه فيه تغيير لملف المحل معدّله على السيرفر، السكريبت بيقف من غير ما يغيّر حاجة وبيرجّع الموقع يشتغل، وgit بيقول اسم الملف.

بعد كده كل تحديث:

```bash
cd ~/domains/teal-toad-150300.hostingersite.com/public_html
bash scripts/deploy.sh git
```

### (ب) بملف ZIP

ارفع ملف الـ ZIP لأي مكان على الاستضافة، مثلًا `~/releases/`، وبعدها:

```bash
cd ~/domains/teal-toad-150300.hostingersite.com/public_html
bash scripts/deploy.sh zip ~/releases/eleraky-abc1234.zip
```

السكريبت بيكتب الملفات الجديدة فوق القديمة ومش بيمسح أي حاجة. ملفات الواجهة القديمة بتفضل موجودة، وده مقصود عشان التابات المفتوحة عند الكاشير ما تقعش.

## السكريبت مش بيلمس إيه

- `.env`.
- `storage/` كله: الصور المرفوعة، واللوجات، ومفاتيح Passport، والنسخ الاحتياطية.
- `public/storage`.
- فولدرات الصور المرفوعة: `public/images` و`public/pwa_images` و`public/store_files`. بيضيف لها الملفات الجديدة بس، وعمره ما بيكتب فوق صورة رفعها المحل.

## خيارات

| المتغير | الاستخدام |
| --- | --- |
| `DRY_RUN=1` | يعرض الخطوات من غير ما ينفّذ حاجة |
| `SKIP_BACKUP=1` | من غير نسخة احتياطية، لو عندك نسخة عملتها بنفسك |
| `PHP=/opt/alt/php83/usr/bin/php` | لو `php` على الاستضافة نسخة أقدم من 8.3 |

مثال:

```bash
DRY_RUN=1 bash scripts/deploy.sh git
```

## قبل أول تحديث بالسكريبت

- `DUMP_PATH` في `.env` على الاستضافة لازم يشاور على `mysqldump`. اعرفه بالأمر `which mysqldump`، وغالبًا هيبقى `DUMP_PATH=mysqldump`. من غيره النسخة الاحتياطية هتفشل والسكريبت هيقف قبل ما يغيّر أي حاجة.
- إعدادات `.env` المقترحة للسيرفر في [`.env.production.example`](../.env.production.example).

## ماتشغّلش `config:cache`

ملاحظات النشر القديمة كانت بتقول تشغّل `php artisan config:cache`. **ماتشغّلوش.** فيه حوالي ٢٠٠ مكان في الكود بيقرا الإعدادات من `.env` مباشرةً، زي بيانات بوابات الـ SMS وحدود مزامنة WooCommerce. بعد `config:cache` القيم دي بترجع فاضية، فمثلًا رسايل الـ SMS بتقف من غير أي رسالة خطأ. لو اتشغّل بالغلط، صلّحه بـ `php artisan config:clear`.

## بعد التحديث

- اطلب من كل المستخدمين يعملوا Ctrl+F5 (الكاشير بالذات).
- لو التحديث فيه ملاحظة نشر في [CHANGELOG.md](CHANGELOG.md)، اقراها الأول.

## الاختبارات قبل الدمج

الاختبارات دي بتشتغل على GitHub مع كل push وكل PR:

| الفحص | الأمر محليًا |
| --- | --- |
| اختبارات PHP (SQLite) | `php artisan test` |
| اختبارات PHP (MySQL) | `DB_DATABASE=stocky_testing php -d memory_limit=1G vendor/bin/phpunit -c phpunit.mysql.xml` |
| تنسيق PHP (الملفات الجديدة بس) | `php vendor/bin/pint --test <الملفات>` |
| تحليل PHP | `php vendor/bin/phpstan analyse --memory-limit=2G` |
| فحص الواجهة | `npm run lint` |
| اختبارات نقطة البيع في المتصفح | `npm run test:e2e` |

`npm run test:e2e` بيبني قاعدة بيانات مؤقتة اسمها `stocky_e2e` من الصفر كل مرة. السكريبت بيرفض يشتغل على أي قاعدة اسمها مش منتهي بـ `_e2e`.

## نصوص الواجهة (الترجمات)

النص الجديد أو المتعدّل بيتكتب في `database/seeders/translations/overrides/ar.php` و`en.php`، **مش في ترحيل جديد**. السكريبت بيشغّل `php artisan translations:sync` بعد الترحيلات. الأمر ده بيعمل حاجتين بس: بيضيف المفاتيح الناقصة، وبيطبّق ملفات الـ overrides. أي نص موجود مش بيتغيّر، وكمان النصوص اللي العميل عدّلها من شاشة الترجمات. تقدر تشوف هيعمل إيه الأول بـ `--dry-run`.

**ماتشغّلش `php artisan db:seed --class=TranslationSeeder` على نسخة شغالة.** ملفات الترجمة الأساسية لسه فيها صياغة البرنامج الأصلية، فالأمر ده بيرجّع نصوص اتراجعت قبل كده، زي «لوحة التحكم» اللي بتبقى «لوحة الإستعلام».
