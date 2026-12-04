<?php

// Phase 4 – W2-A: exchange, discount approval, audit log, customer price tiers.
return [
    // Exchange (استبدال)
    'exchange_reason_required' => 'اكتب سبب الاستبدال.',
    'exchange_no_returned' => 'اختار صنف واحد على الأقل يرجع من الفاتورة الأصلية.',
    'exchange_no_new_items' => 'ضيف الأصناف الجديدة اللي العميل هياخدها. لو مش هياخد حاجة استخدم المرتجع العادي.',
    'exchange_line_not_on_sale' => 'السطر ده مش موجود في الفاتورة الأصلية.',
    'exchange_sale_not_found' => 'الفاتورة الأصلية مش موجودة أو اتحذفت.',
    'exchange_sale_not_completed' => 'الفاتورة الأصلية مش مكتملة، مينفعش الاستبدال منها.',
    'exchange_other_branch' => 'الفاتورة الأصلية من فرع «:branch» ومعندكش صلاحية عليه. الاستبدال لازم يتعمل من حد له صلاحية على الفرعين.',
    'exchange_tracked_item' => 'الصنف «:name» متتبع بسيريال أو تشغيلة، استخدم المرتجع العادي وفاتورة جديدة.',
    'exchange_difference_changed' => 'فرق الاستبدال اتغير (المحسوب على السيرفر :amount). حدّث الشاشة وجرب تاني.',
    'exchange_overpaid' => 'المدفوع أكبر من فرق الاستبدال (:amount).',
    'exchange_method_not_allowed' => 'طريقة الدفع دي مش متاحة في الاستبدال. استخدم النقدي أو طريقة تانية.',
    'exchange_refund_mode' => 'اختار إزاي هيرجع الفرق للعميل: من الدرج أو رصيد له.',
    'exchange_refund_permission' => 'معندكش صلاحية رد فلوس المرتجعات من الدرج.',
    'exchange_refund_cash_method' => 'اختار طريقة دفع نقدية لرد الفرق من الدرج.',
    'exchange_refund_cap' => 'الفاتورة الأصلية مش مدفوعة بالكامل: أقصى رد نقدي :amount. الباقي يتسجل رصيد للعميل.',
    'exchange_credit_permission' => 'معندكش صلاحية تسيب فرق الاستبدال رصيد للعميل.',
    'exchange_credit_walkin' => 'مينفعش تسيب رصيد لعميل نقدي (العميل الافتراضي). اختار عميل مسجل أو رد الفرق من الدرج.',
    'exchange_locked' => 'المستند ده جزء من عملية استبدال، مينفعش يتعدل أو يتحذف لوحده.',
    'exchange_failed' => 'تعذّر حفظ الاستبدال. حاول مرة تانية.',
    'exchange_note' => 'استبدال من فاتورة :ref — السبب: :reason',
    'audit_forbidden' => 'مش مسموح لك تشوف سجل العمليات.',
    'discount_needs_approval' => 'الخصم ده أكبر من المسموح لك (خصم صنف :line% / خصم فاتورة :invoice%). محتاج موافقة مدير.',
    'discount_approval_invalid' => 'موافقة المدير مش صالحة أو انتهت أو اتستخدمت قبل كده. اطلب موافقة جديدة.',
    'discount_approver_invalid' => 'المدير ده مش متاح للموافقة على الخصم (مش مفعّل، أو مالوش صلاحية، أو مش في الفرع ده، أو مالوش رقم سري).',
    'discount_pin_wrong' => 'الرقم السري غلط. فاضل :left محاولات.',
    'discount_pin_locked' => 'الرقم السري اتقفل بسبب محاولات غلط كتير. جرّب بعد :minutes دقيقة.',
    'discount_pin_format' => 'الرقم السري لازم يكون من 4 لـ 6 أرقام.',
    'discount_pin_password' => 'كلمة المرور غلط.',
];
