# العراقي — المرحلة 3: اللغة العربية وتجربة الاستخدام

هذا التحديث يوحّد المصطلحات العربية في البرنامج على لغة السوق المصري، ويكمّل الترجمات الناقصة، ويحسّن رسائل الخطأ والقائمة الجانبية والبحث السريع.

## ما الذي سيلاحظه المستخدمون

- **مصطلحات موحّدة:** «العميل/العملاء» بدل «الزبون»، «المخزن/المخازن» بدل «المستودع» (و«الفرع أو المخزن» في الأماكن التي تعني الفرع مثل اختيار الفرع وصلاحيات الفروع وأرباح الفروع)، «التالف» بدل «الأضرار»، «مرتجع مبيعات» و«مرتجع مشتريات» بدل «عائد المبيعات/المشتريات»، «الموردين»، «المنتجات».
- **لا مزيد من الكلام الإنجليزي:** 186 كلمة كانت تظهر بالإنجليزي في الواجهة العربية (المدينة، ملاحظة، الوصف، عرض التفاصيل، مسودة، متاح…) أصبحت عربية، وكذلك صفحة إعدادات النظام بالكامل تقريبًا، وشريط البحث العلوي، والإشعارات، وعنوان تبويب المتصفح لكل صفحة.
- **رسائل خطأ واضحة:** بدل «بيانات غير صحيحة» في كل مكان، تظهر الآن رسالة السيرفر الحقيقية (مثلاً «الكمية غير متاحة» أو «هذا الحقل مطلوب»)، أو رسالة مفهومة: لا توجد صلاحية، السجل غير موجود، مشكلة في السيرفر، أو انقطاع الإنترنت.
- **قائمة التقارير مرتّبة:** التقارير (64 تقريرًا) مقسّمة إلى 6 مجموعات: المبيعات، المخزون، المشتريات، الحسابات، العملاء والموردين، النظام. وتقارير الموديولات المقفولة (الصيانة، الموارد البشرية، المصروفات والإيداعات عند قفل الحسابات) لا تظهر.
- **بحث سريع عن أي صفحة:** اضغط **Ctrl+K** (أو ⌘K على الماك) أو زر العدسة أعلى الشاشة، واكتب جزءًا من اسم الصفحة بالعربي أو الإنجليزي ثم Enter. البحث يتجاهل الهمزات والتشكيل (أ/إ/آ، ة/ه، ى/ي) ويعرض فقط الصفحات المسموح للمستخدم بفتحها.
- **ملخص اليوم** (زر الرسم الدائري أعلى الشاشة) يظهر فقط لمن عنده صلاحية «تقارير الأرباح» لأنه يعرض الربح.
- **العملة بعد المبلغ** في الواجهة العربية: «1,250.00 ج.م». الواجهة الإنجليزية كما هي.
- **إعدادات النظام:** تبويبات «الفاتورة الإلكترونية (ZATCA)» و«الصيدلية» و«بيانات تجريبية» مخفية لأنها لا تخص النشاط (تظهر تلقائيًا لو كانت الخاصية مفعّلة). وشاشة صلاحيات الأدوار لا تعرض مجموعات صلاحيات الموديولات المقفولة (والصلاحيات الموجودة في الدور لا تُحذف).
- **الموبايل وسهولة الاستخدام:** أزرار الجداول الصغيرة أكبر على الموبايل لسهولة الضغط، وعناوين الفلاتر مربوطة بالحقول لقارئ الشاشة، وأزرار الأيقونات لها أسماء، ونص التذييل أوضح.
- **الجداول:** أكبر حجم صفحة أصبح 500 صف بدل «الكل»، لتجنّب تعليق الجهاز مع البيانات الكبيرة. التصدير والطباعة ما زالا يشملان كل الصفوف.

## خطوات التشغيل على السيرفر

1. رفع الكود الجديد وبناء الواجهة (npm run build) كالمعتاد.
2. تشغيل الترحيلات:

```bash
php artisan migrate --path=database/migrations/2026_12_05_500001_eleraky_arabic_wording_and_missing_translations.php --force
php artisan migrate --path=database/migrations/2026_12_05_500002_hide_unused_system_settings_sections.php --force
```

   (أو `php artisan migrate --force` لتشغيل كل الجديد.)
3. **تحديث المتصفح** (Ctrl+F5 أو تحديث عادي): الترجمات تُقرأ من قاعدة البيانات عند فتح البرنامج، فلن تظهر الكلمات الجديدة في صفحة مفتوحة من قبل حتى يتم تحديثها.

ملاحظات:
- الترحيل الأول يكتب 849 صفًا عربيًا و1197 صفًا إنجليزيًا حسب (اللغة، المفتاح)، ويمكن تشغيله أكثر من مرة بأمان.
- **أي ترجمة عدّلها العميل بنفسه** من «الإعدادات ← اللغات» لا يتم تغييرها.
- تحديث البرنامج من شاشة «التحديثات» يعيد تشغيل ملف الترجمة الأصلي (TranslationSeeder) وقد يرجّع بعض الكلمات القديمة؛ في هذه الحالة أعد كتابة الترجمات فقط (بدون أي rollback) بالأمر:

```bash
php artisan tinker --execute="(require database_path('migrations/2026_12_05_500001_eleraky_arabic_wording_and_missing_translations.php'))->up();"
```

- لإظهار تبويب مخفي في إعدادات النظام: احذف المفتاح المقابل (`/settings/zatca` أو `/settings/pharmacy` أو `/settings/demo-data`) من `settings.module_flags`. زر «استعادة الافتراضي» في شاشة الموديولات يمسح هذه المفاتيح أيضًا فتعود التبويبات للظهور.

## جدول المصطلحات (Glossary)

| المصطلح | القاعدة |
|---|---|
| Customer / Customers | العميل / العملاء (وليس الزبون/الزبائن) |
| Warehouse / Warehouses | المخزن / المخازن (وليس المستودع) |
| Warehouse بمعنى الفرع | الفرع أو المخزن / الفروع والمخازن |
| Damages | التالف |
| Products | المنتجات |
| Sale return | مرتجع مبيعات |
| Purchase return | مرتجع مشتريات |
| Supplier | مورد / الموردين |

### المفاتيح التي تغيّرت (117)

| المفتاح | القيمة القديمة | القيمة الجديدة |
|---|---|---|
| `Choose_Customer` | اختر الزبون | اختر العميل |
| `Customer` | الزبون | العميل |
| `CustomerCode` | رمز الزبون | كود العميل |
| `CustomerManagement` | إدارة الزبائن | إدارة العملاء |
| `Customers` | الزبائن | العملاء |
| `CustomersList` | قائمة الزبائن | قائمة العملاء |
| `SelectCustomer` | اختر الزبون | اختر العميل |
| `Customer_Provider` | العميل/المزود | العميل/المورد |
| `Warehouse` | المستودع | المخزن |
| `warehouse` | المستودع | المخزن |
| `Warehouses` | مستودعات | المخازن |
| `warehouses` | مستودعات | المخازن |
| `Batch_Qty_Edit_Hint` | تغيير الكمية سيعدّل المخزون المتاح في المستودع بمقدار الفرق. | تغيير الكمية سيعدّل المخزون المتاح في المخزن بمقدار الفرق. |
| `ChangeWarehouse` | تغيير المستودع | تغيير المخزن |
| `DefaultWarehouse` | المستودع الافتراضي | المخزن الافتراضي |
| `Enter_City_Warehouse` | أدخل مدينة المستودع | أدخل مدينة المخزن |
| `Enter_Country_Warehouse` | أدخل بلد المستودع | أدخل دولة المخزن |
| `Enter_Email_Warehouse` | أدخل البريد الإلكتروني للمستودع | أدخل البريد الإلكتروني للمخزن |
| `Enter_Name_Warehouse` | أدخل اسم المستودع | أدخل اسم المخزن |
| `Enter_Phone_Warehouse` | أدخل هاتف المستودع | أدخل تليفون المخزن |
| `Enter_ZipCode_Warehouse` | أدخل الرمز البريدي للمستودع | أدخل الرمز البريدي للمخزن |
| `FromWarehouse` | من المستودع | من المخزن |
| `ToWarehouse` | إلى المستودع | إلى المخزن |
| `No_Batches_Available` | لا توجد دفعات متاحة لهذا المنتج في المستودع المحدد | لا توجد دفعات متاحة لهذا المنتج في المخزن المحدد |
| `No_Warehouse` | لا يوجد مستودع | لا يوجد مخزن |
| `No_Warehouses` | لا توجد مستودعات متاحة | لا توجد مخازن متاحة |
| `Opening_Batch_Help` | يحتوي هذا المنتج على مخزون غير مُسنَد إلى أي دفعة (من مشتريات تمت قبل تفعيل تتبّع الدفعات). أسنِده إلى دفعات افتتاحية مع تواريخ صلاحية ليصبح قابلاً للبيع مع تتبّع الدفعات. لن يتغيّر مخزون المستودع. | هذا المنتج عليه مخزون غير مربوط بأي دفعة (من مشتريات تمت قبل تفعيل تتبّع الدفعات). اربطه بدفعات افتتاحية بتواريخ صلاحية ليصبح قابلاً للبيع مع تتبّع الدفعات. لن يتغيّر مخزون المخزن. |
| `Search_Warehouses` | ابحث عن مستودعات… | ابحث في المخازن… |
| `Search_quotations_ph` | ابحث في عروض الأسعار (المرجع، الحالة، المستودع، العميل) | ابحث في عروض الأسعار (المرجع، الحالة، المخزن، العميل) |
| `Search_returns_ph` | ابحث في المرتجعات (المرجع، الحالة، حالة الدفع، مرجع البيع، المستودع) | ابحث في المرتجعات (المرجع، الحالة، حالة الدفع، مرجع البيع، المخزن) |
| `Search_sales_ph` | ابحث في المبيعات (المرجع، الحالة، حالة الدفع، المستودع، العميل) | ابحث في المبيعات (المرجع، الحالة، حالة الدفع، الفرع أو المخزن، العميل) |
| `SendToWarehouse` | إرسال إلى المستودع | إرسال إلى المخزن |
| `Show_Warehouse` | عرض المستودع | عرض المخزن |
| `Stock_Inventory_Valuation` | تقييم مخزون المستودع | تقييم مخزون المخزن |
| `Stock_Valuation_Hint` | تُحتسب التقييمات للمستودع المحدد. | يتم حساب التقييم للمخزن المحدد. |
| `Value_By_Warehouse` | قيمة الأصول حسب المستودع | قيمة الأصول حسب المخزن |
| `WarehouseIdentical` | لا يمكن أن يكون المستودعين متطابقين | لا يمكن أن يكون المخزنان متطابقين |
| `WarehouseStockChart` | مخطط المخزون  المستودعات | رسم بياني لمخزون المخازن |
| `Warehouse_Locations` | مواقع المستودعات | أماكن التخزين داخل المخازن |
| `Warehouse_Locations_Tab_Help` | حدّد مواقع الرفوف داخل كل مستودع (مثل: الممر 2 – الرف B). اربطها بالمنتجات لتوضيح مكان تخزين الأصناف فعليًا. | حدّد أماكن الرفوف داخل كل مخزن (مثل: الممر 2 – الرف B). اربطها بالمنتجات لتوضيح مكان تخزين الأصناف فعليًا. |
| `Warehouse_Stock` | مخزون المستودع | مخزون المخزن |
| `Warehouse_Variants_Stock` | مخزون متغيرات المستودع | مخزون متغيرات المنتج في المخزن |
| `Warehouse_report` | تقرير المستودع | تقرير المخزن |
| `Warehouses_Affected` | مستودع متأثر | المخازن المتأثرة |
| `Write_Off_Confirm` | سيؤدي هذا إلى تصفير الدفعة {batch} ({product}) وتقليل مخزون المستودع بمقدار {qty}. هل تريد المتابعة؟ | سيتم تصفير الدفعة {batch} ({product}) وتقليل مخزون المخزن بمقدار {qty}. هل تريد المتابعة؟ |
| `Access_Warehouses` | الوصول إلى المستودعات | الوصول إلى الفروع والمخازن |
| `Warehouse_Access` | صلاحية الوصول إلى المستودعات | صلاحية الوصول إلى الفروع والمخازن |
| `AllWarehouses` | كل المستودعات | كل الفروع والمخازن |
| `All_Warehouses` | جميع المستودعات | كل الفروع والمخازن |
| `Some_warehouses` | بعض المستودعات | بعض الفروع والمخازن |
| `By_Warehouse` | حسب المستودع | حسب الفرع أو المخزن |
| `ChooseWarehouse` | اختر المستودع | اختر الفرع أو المخزن |
| `Choose_Warehouse` | اختر المستودع | اختر الفرع أو المخزن |
| `Select_Warehouse` | اختر المستودع | اختر الفرع أو المخزن |
| `SelectWarehouse` | الرجاء اختيار المستودع | اختر الفرع أو المخزن |
| `Please_select_warehouse` | يُرجى اختيار مستودع | من فضلك اختر الفرع أو المخزن |
| `PleaseSelectWarehouse` | يرجى تحديد المستودع قبل اختيار أي منتج | اختر الفرع أو المخزن قبل اختيار أي منتج |
| `Filter_by_warehouse` | تصفية بالمستودع | تصفية حسب الفرع أو المخزن |
| `ManagementWarehouse` | إدارة المستودعات | إدارة الفروع والمخازن |
| `Profit by Warehouse` | الأرباح حسب المستودع | الأرباح حسب الفرع أو المخزن |
| `Sales_by_Month_and_Warehouse` | المبيعات حسب الشهر والمستودع | المبيعات حسب الشهر والفرع |
| `Warehouses_By_Profit` | المستودعات حسب الربح | الفروع والمخازن حسب الربح |
| `Warehouses_Tab_Help` | أدر مستودعاتك (المتاجر/الفروع). كل مستودع يحتفظ بمخزونه الخاص، وكل مستند — مبيعات، مشتريات، تحويلات، تسويات — يُسجَّل على أحدها. | أدر الفروع والمخازن. كل فرع أو مخزن له رصيد مخزون مستقل، وكل مستند — مبيعات، مشتريات، تحويلات، تسويات — يُسجَّل على واحد منها. |
| `Damages` | الأضرار | التالف |
| `Damage` | تالف | تالف |
| `Create_Damage` | إضافة ضرر | إضافة تالف |
| `Edit_Damage` | تعديل الضرر | تعديل التالف |
| `Damage_Detail` | تفاصيل الضرر | تفاصيل التالف |
| `Pre_existing_damage_scratches_etc` | أضرار أو خدوش موجودة مسبقاً، إلخ. | تلف أو خدوش موجودة مسبقًا، إلخ. |
| `Products` | منتجات | المنتجات |
| `Suppliers` | الموردون | الموردين |
| `Provider_Name` | Provider Name | اسم المورد |
| `SalesReturn` | عائد المبيعات | مرتجع مبيعات |
| `Sales_Return` | مرتجع المبيعات | مرتجع مبيعات |
| `Sell_Return` | عائد بيع | مرتجع مبيعات |
| `PurchasesReturn` | عائد المشتريات | مرتجع مشتريات |
| `Purchase_Return` | مرتجع المشتريات | مرتجع مشتريات |
| `CreateSaleReturn` | إنشاء عائد بيع | إنشاء مرتجع مبيعات |
| `EditSaleReturn` | تحرير إرجاع البيع | تعديل مرتجع مبيعات |
| `CreatePurchaseReturn` | إنشاء إرجاع الشراء | إنشاء مرتجع مشتريات |
| `EditPurchaseReturn` | تحرير إرجاع الشراء | تعديل مرتجع مشتريات |
| `CreateReturnCustomer` | إنشاء إرجاع العميل | إنشاء مرتجع عميل |
| `EditReturnCustomer` | تحرير إرجاع العميل | تعديل مرتجع عميل |
| `CreateReturnSupplier` | إنشاء إرجاع المورد | إنشاء مرتجع لمورد |
| `EditReturnSupplier` | تحرير إرجاع المورد | تعديل مرتجع مورد |
| `Return` | مرتجعة | مرتجع |
| `Returns` | العوائد | المرتجعات |
| `AddReturn` | إضافة مرتجعة | إضافة مرتجع |
| `DeleteReturn` | حذف  المرتجعة | حذف المرتجع |
| `EditReturn` | تحرير المرتجعة | تعديل المرتجع |
| `ReturnDetail` | تفاصيل  المرتجعة | تفاصيل المرتجع |
| `EmailReturn` | إرسال المرتجعة في البريد الإلكتروني | إرسال المرتجع بالبريد الإلكتروني |
| `Return_Info` | معلومات العودة | بيانات المرتجع |
| `ReturnAlreadyPaid` | لا يمكنك التعديل لأن هذه المرتجعة  مكتملة الدفع  بالفع | لا يمكن التعديل لأن هذا المرتجع مدفوع بالكامل |
| `Return_exist_for_the_Transaction` | العودة موجودة في هذه الصفقة | يوجد مرتجع على هذه العملية |
| `erroSale` | هذا البيع مرتبط بالفعل بالعودة! | هذه الفاتورة عليها مرتجع بالفعل! |
| `QtyBack` | كمية العوائد | الكمية المرتجعة |
| `Qty_return` | إرجاع الكمية | الكمية المرتجعة |
| `TotalReturn` | مجموع العوائد | إجمالي المرتجعات |
| `TotalReturns` | إجمالي العائدات | إجمالي المرتجعات |
| `Total_return_purchases` | إجمالي عوائد المشتريات | إجمالي مرتجعات المشتريات |
| `Total_return_sales` | إجمالي عوائد المبيعات | إجمالي مرتجعات المبيعات |
| `Total_Purchase_Return` | إجمالي مرتجعات الشراء | إجمالي مرتجعات المشتريات |
| `Total_Sell_Return` | إجمالي مرتجعات البيع | إجمالي مرتجعات المبيعات |
| `Sell_return_due` | ديون عوائد البيع | المستحق من مرتجعات المبيعات |
| `Purchase_return_due` | ديون عوائد الشراء | المستحق من مرتجعات المشتريات |
| `Total_Sell_Return_Due` | إجمالي الديون عائد البيع | إجمالي المستحق من مرتجعات المبيعات |
| `Total_Purchase_Return_Due` | إجمالي ديون عوائد الشراء | إجمالي المستحق من مرتجعات المشتريات |
| `pay_all_sell_return_due_at_a_time` | دفع جميع ديون عائد البيع في وقت واحد | سداد كل مستحقات مرتجعات المبيعات مرة واحدة |
| `pay_all_purchase_return_due_at_a_time` | دفع جميع ديون عوائد الشراء في وقت واحد | سداد كل مستحقات مرتجعات المشتريات مرة واحدة |
| `payments_Purchases_Return` | مدفوعات مشتريات العودة | مدفوعات مرتجعات المشتريات |
| `payments_Sales_Return` | مدفوعات إرجاع المبيعات | مدفوعات مرتجعات المبيعات |
| `Reports_payments_Purchase_Return` | تقارير مدفوعات مرتجعات الشراء | تقرير مدفوعات مرتجعات المشتريات |
| `Reports_payments_Sale_Return` | تقارير مدفوعات مرتجعات البيع | تقرير مدفوعات مرتجعات المبيعات |
| `Reports_payments_Return_Suppliers` | تقارير المدفوعات عودة الموردين | تقرير مدفوعات مرتجعات الموردين |
| `Reports_payments_Return_Customers` | تقارير المدفوعات المرتجعة للعملاء | تقرير مدفوعات مرتجعات العملاء |
| `Delete_Text` | !لن تتمكن من التراجع عن هذا | لن تتمكن من التراجع عن هذا الإجراء! |

### قيم عربية كانت مكتوبة بالإنجليزي (186)

`Accepted`, `Action_Item`, `Activity_Log`, `Add_Amenity`, `Add_Category`, `Add_Note`, `Add_Participants`, `Add_Property`, `Agenda`, `Agent_Information`, `Agent_Name`, `All_Customers`, `API_Key`, `API_Secret`, `API_URL`, `Area_Unit`, `Assigned_To`, `Attachments`, `Attendance_Rate`, `Attendance_Status`, `Available`, `Available_Variables`, `Batch_Size`, `Bathrooms`, `Bedrooms`, `Campaign`, `Campaign_Details`, `Campaign_History`, `Campaign_List`, `Campaign_Scheduling_Settings`, `Campaign_Type`, `Campaigns_By_Status`, `Choose_file`, `Choose_files`, `City`, `Comma_separated`, `Content`, `Create_Campaign`, `Customer_Engagement`, `Decision`, `Declined`, `Default_Sender_Information`, `Default_Sender_Name`, `Default_Store_Theme`, `Delivery_Status`, `Description`, `Draft`, `Due_Date`, `Duplicate`, `Edit_Campaign`, `Edit_Category`, `Edit_Property`, `Edit_Segment`, `Edit_Template`, `Email_Campaign`, `Email_SMTP_Configuration`, `Email_Subject`, `Enable_Email`, `Enable_Scheduling`, `Enable_SMS`, `Enable_WhatsApp`, `End_Time`, `Extra_Parameters`, `Failed_Messages`, `Featured`, `Featured_Image`, `Features_Amenities`, `For_Rent`, `For_Sale`, `From_Email`, `From_Name`, `Gallery`, `Garage`, `HTTP_Method`, `In_Progress`, `Inquiry_Details`, `Invitation_Status`, `Invitations_Sent`, `Invited`, `Join`, `Join_Meeting`, `Last_Purchase_Date`, `Last_Purchase_From`, `Last_Purchase_To`, `Latitude`, `Longitude`, `Manage_Attendance`, `Mark_as_Featured`, `Marketing_Dashboard`, `Marketing_Management`, `Marketing_Statistics`, `Marketing_Templates`, `Marketing_Tools`, `Matching_Customers`, `Meeting`, `Meeting_Date`, `Meeting_Details`, `Meeting_Location`, `Meeting_Notes`, `Meeting_Title`, `Meeting_Type`, `Message_Content`, `Message_Field_Name`, `New_Campaign`, `New_Meeting`, `New_Segment`, `New_Template`, `No_Meetings_Scheduled`, `Note`, `Notes_And_Minutes`, `Ongoing`, `Ongoing_Meetings`, `Organizer`, `Participant`, `Participants`, `Period`, `Personalization_Variables`, `Phone_Number_ID`, `Platform`, `Preview_Segment`, `Property`, `Property_Information`, `Property_Title`, `Property_Type`, `Purpose`, `Read`, `Real_Estate_Theme`, `Realm`, `Recent_Campaign_Activity`, `Recipient_Field_Name`, `Recipients`, `Region`, `Reminder`, `Reminder_Minutes`, `Rented`, `Responded`, `Save_Attendance`, `Save_Segment`, `Save_Settings`, `Schedule_Campaign`, `Schedule_Date_Time`, `Scheduled`, `Segment`, `Segment_Name`, `Segments`, `Select_Participants`, `Select_Segment`, `Select_Template`, `Send_Campaign`, `Send_Immediately`, `Send_Invitations`, `Send_Now`, `Sender_ID`, `Sending`, `SEO_Keywords`, `SEO_Title`, `Skipped`, `SMS_Campaign`, `SMS_Provider_Configuration`, `Sold`, `Specific_Segment`, `Specifications`, `Start_Time`, `Store_Theme`, `Store_Theme_Hint`, `Template`, `Template_Name`, `Templates`, `Tentative`, `This_Week`, `Today_Meetings`, `Total_Amount_Spent`, `Total_Emails_Sent`, `Total_Messages_Sent`, `Total_Purchases_Max`, `Total_Purchases_Min`, `Total_SMS_Sent`, `Total_Spent_Max`, `Total_Spent_Min`, `Total_WhatsApp_Sent`, `Upload_Attachment`, `Use_Template`, `View_Details`, `WhatsApp_API_Configuration`, `WhatsApp_Campaign`, `WhatsApp`

### إضافات أخرى في نفس الترحيل

- 144 مفتاحًا تستخدمه الواجهة ولم يكن له ترجمة عربية (صلاحيات، إعدادات SMS المخصصة، التحديثات، أرقام السيريال، استيراد CSV…).
- 265 عنوانًا لتبويب المتصفح (مثل «إضافة منتج»، «تقرير المبيعات»).
- 102 نصًا من صفحة إعدادات النظام، و30 نصًا جديدًا (مجموعات التقارير، البحث السريع، الإشعارات، رسائل الخطأ).
- 757 قيمة إنجليزية كانت ناقصة في قاعدة البيانات (منسوخة من ملف en.php).
