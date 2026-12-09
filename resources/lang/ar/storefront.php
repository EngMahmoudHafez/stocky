<?php

// Phase 4 – W2-C: online storefront (swatches, notify me, guest checkout,
// order lookup, shipment tracking, WhatsApp, SEO).
return [
    // Swatches
    'sold_out' => 'خلصان',
    'choose_size' => 'اختار المقاس',
    'choose_attribute' => 'اختار :name',

    // Notify me when available
    'notify_title' => 'نبّهني لما يتوفر',
    'notify_hint' => 'سيب إيميلك وهنبعتلك أول ما المقاس ده يرجع.',
    'notify_button' => 'نبّهني',
    'email' => 'الإيميل',
    'notify_email_invalid' => 'اكتب إيميل صحيح.',
    'notify_failed' => 'حصلت مشكلة، جرّب تاني.',
    'notify_saved' => 'تمام! هنبعتلك إيميل أول ما يتوفر.',
    'notify_variant_required' => 'اختار اللون والمقاس الأول.',
    'notify_in_stock' => 'المقاس ده متوفر دلوقتي، تقدر تطلبه.',
    'notify_mail_subject' => ':product رجع تاني!',
    'notify_mail_title' => 'اللي كنت مستنيه رجع',
    'notify_mail_body' => 'الصنف :product رجع متوفر في :store. الكميات محدودة، الحق اطلبه.',
    'notify_mail_button' => 'اطلب دلوقتي',
    'notify_mail_footer' => 'بعتنالك الإيميل ده عشان طلبت ننبّهك. مش هنبعت تاني على نفس الطلب.',

    // Guest checkout
    'guest_continue' => 'كمّل من غير حساب',
    'guest_continue_hint' => 'الدفع عند الاستلام بس، وتقدر تتابع طلبك برقمه ورقم موبايلك.',
    'guest_notice' => 'بتطلب من غير حساب: الدفع عند الاستلام.',
    'guest_login_instead' => 'عندك حساب؟ سجّل دخول',
    'email_optional' => 'الإيميل (اختياري، عشان يوصلك تأكيد الطلب)',
    'guest_cod_only' => 'الطلب من غير حساب بالدفع عند الاستلام بس.',
    'guest_phone_invalid' => 'اكتب رقم موبايل مصري صحيح (11 رقم يبدأ بـ 010 أو 011 أو 012 أو 015).',
    'guest_daily_cap' => 'وصلت لأقصى عدد طلبات النهارده من الرقم ده. كلّمنا لو محتاج طلب تاني.',
    'coupon_needs_login' => 'الكوبون ده محتاج تسجيل دخول.',

    // Order lookup
    'lookup_title' => 'تابع طلبك',
    'lookup_hint' => 'اكتب رقم الطلب ورقم الموبايل اللي طلبت بيه.',
    'lookup_button' => 'دوّر على الطلب',
    'lookup_not_found' => 'مش لاقيين طلب بالرقم ده والموبايل ده. راجع البيانات وجرّب تاني.',
    'order_number' => 'رقم الطلب',
    'status_pending' => 'مستني التأكيد',
    'status_confirmed' => 'اتأكد',
    'status_shipped' => 'اتشحن',
    'status_delivered' => 'اتسلّم',
    'status_cancelled' => 'اتلغى',
    // Shipment tracking
    'shipment_title' => 'الشحنة',
    'carrier' => 'شركة الشحن',
    'tracking_number' => 'رقم التتبع',
    'track_shipment' => 'تتبّع الشحنة',
    'tracking_cancelled_order' => 'الطلب ده ملغي، مينفعش نضيف له بيانات شحن.',
    'shipped_mail_subject' => 'طلبك :ref اتشحن',
    'shipped_mail_title' => 'طلبك في الطريق ليك',
    'shipped_mail_body' => 'طلبك رقم :ref من :store خرج للشحن. هتلاقي بيانات الشحنة تحت.',
    // WhatsApp
    'wa_button' => 'كلّمنا على واتساب',
    'wa_general_message' => 'أهلاً :store، عندي استفسار.',
    'wa_product_message' => 'أهلاً، عندي استفسار عن المنتج ده: :product',
    'whatsapp_invalid' => 'رقم الواتساب مش مظبوط. اكتبه زي 01001234567 أو بكود الدولة زي +966…',
    'wa_confirm_hello' => 'أهلاً :name،',
    'wa_confirm_customer' => 'يا فندم',
    'wa_confirm_intro' => 'معاك :store. حابين نأكد طلبك رقم :ref:',
    'wa_confirm_items' => 'عدد القطع: :count',
    'wa_confirm_total' => 'الإجمالي: :total :currency',
    'wa_confirm_cod' => '(الدفع عند الاستلام)',
    'wa_confirm_address' => 'العنوان: :address',
    'wa_confirm_ask' => 'لو البيانات مظبوطة ابعتلنا «تمام» ونجهّز الطلب للشحن.',
];
