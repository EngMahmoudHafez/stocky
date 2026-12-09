<?php

// New or reworded UI strings go here (key => text), not in a new migration.
// `php artisan translations:sync` (run by scripts/deploy.sh after migrate)
// applies them on every install; rows the client edited in the Translations
// screen (is_customized) are never overwritten.

return [
    'Product_Attributes' => 'خصائص المنتجات',
    'Product_Attributes_Hint' => 'هنا بتحدد إيه اللي منتجاتك بتختلف فيه: لون، مقاس، سعة، نكهة، حجم، وزن… وتضيف قيم كل خاصية. في شاشة الصنف بتختار لحد ٣ خصائص، والمتغيرات بتتعمل منها.',
    'Product_Attributes_Empty' => 'مفيش خصائص لسه. اضغط «إضافة» وابدأ بأول خاصية.',
    'Product_Attribute_BuiltIn' => 'أساسية',
    'Product_Attribute_Type' => 'النوع',
    'Product_Attribute_Type_Select' => 'قائمة قيم',
    'Product_Attribute_Type_Color' => 'ألوان',
    'Product_Attribute_No_Values' => 'لسه مفيش قيم',
    'Product_Attribute_Delete_Confirm' => 'تمسح الخاصية دي وكل قيمها؟',
    'Product_Attribute_Name' => 'اسم الخاصية',
    'Product_Attribute_Name_En' => 'الاسم بالإنجليزي',
    'Product_Attribute_Name_Placeholder' => 'مثلًا: السعة، النكهة، الحجم',
    'Product_Attribute_Name_Required' => 'اكتب اسم الخاصية.',
    'Product_Attribute_Unit' => 'الوحدة',
    'Product_Attribute_Unit_Hint' => 'اختياري: بتظهر جنب الاسم، زي «مل» أو «جيجا».',
    'Product_Attribute_Filterable' => 'تظهر فلتر في المتجر الأونلاين',
    'Product_Attribute_Values' => 'القيم',
    'Product_Attribute_Values_Hint' => 'ترتيبها هنا هو ترتيبها في الشاشات. أي قيمة جديدة بتكتبها في شاشة الصنف بتتضاف هنا لوحدها.',
    'Product_Attribute_Value' => 'القيمة',
    'Product_Attribute_Value_Used' => 'عدد الأصناف والمتغيرات اللي بتستخدم القيمة دي (مينفعش تتمسح)',
    'Product_Attribute_Add_Value' => 'اكتب قيمة واضغط Enter (أو كذا قيمة بينهم فاصلة)',
    'Product_Attribute_Products' => 'الأصناف',
    'Move_Up' => 'لفوق',
    'VariantDuplicate' => 'المتغير ده موجود بالفعل.',
    'Pos_matrix_title' => 'اختار المتغير',
    'Pos_matrix_empty' => 'مفيش متغيرات للصنف ده',
    'Pos_matrix_load_failed' => 'معرفناش نحمّل المتغيرات',
    'Pos_matrix_variant' => 'المتغير',
    'Business_Type' => 'نوع النشاط',
    'Business_Type_Help' => 'اختار نوع المحل عشان شاشة الصنف تعرض الحقول اللي بتحتاجها بس. ده بيخفي ويظهر الحقول بس، ومفيش أي بيانات بتتمسح.',
    'Business_Type_Clothing' => 'ملابس وأحذية (دليل المقاسات، الخامة، الموسم)',
    'Business_Type_Pharmacy' => 'صيدلية (الاسم العلمي، التركيز، الروشتة)',
    'Business_Type_Electronics' => 'إلكترونيات وأجهزة (الضمان)',
    'Business_Type_Auto_Parts' => 'قطع غيار سيارات (توافق السيارات)',
    'Pharmacy_Details' => 'بيانات الصيدلية',
];
