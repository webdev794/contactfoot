<?php

// Emails sent by the site (part 3a, Q21): the release ships backend/ only, so these texts live here, not in the shared
// locale files. Written by hand (not checked by native speakers yet).
return [
    'footer' => 'تصلك هذه الرسالة من Contactfoot، منصة كرة القدم مع أندية موثّقة. لا تطلب Contactfoot أبدًا المال للانضمام إلى نادٍ أو إلى اختبار.',
    'test' => [
        'subject' => 'رسالة اختبار من Contactfoot',
        'body' => 'هذه رسالة اختبار أُرسلت من صفحة الإدارة: تستطيع Contactfoot إرسال الرسائل بهذه الإعدادات.',
    ],
    'guardian' => [
        'subject' => 'يطلب منك :name أن تكون وليّ أمره أو الوصي عليه على Contactfoot',
        'subject_unnamed' => 'يطلب منك لاعب صغير أن تكون وليّ أمره أو الوصي عليه على Contactfoot',
        'intro' => 'أدخل :name، وهو لاعب دون 18 عامًا، عنوان البريد هذا على أنه عنوان وليّ أمره أو الوصي القانوني عليه على Contactfoot.',
        'intro_unnamed' => 'أدخل لاعب دون 18 عامًا عنوان البريد هذا على أنه عنوان وليّ أمره أو الوصي القانوني عليه على Contactfoot.',
        'how' => 'إذا كنت وليّ أمره أو الوصي القانوني عليه وعمرك 18 عامًا أو أكثر، فافتح الرابط أدناه وسجّل الدخول بعنوان البريد هذا، أو أنشئ به حسابًا مجانيًا، ثم اقبل الطلب أو ارفضه في «جوازي».',
        'button' => 'الرد على الطلب',
        'expires' => 'يعمل الرابط حتى :date.',
        'not_you' => 'إذا لم تكن وليّ أمر هذا اللاعب أو الوصي عليه، فتجاهل هذه الرسالة: لن يحدث شيء من دونك.',
    ],
    // Email check (Q21, decisions.md 2026-12-30): the link that confirms a new account's or a changed address.
    'email_check' => [
        'subject' => 'أكّد عنوان بريدك الإلكتروني على Contactfoot',
        'intro' => 'افتح الرابط أدناه لتأكيد أن عنوان البريد الإلكتروني هذا يخص حسابك على Contactfoot.',
        'button' => 'تأكيد عنوان بريدي الإلكتروني',
        'expires' => 'يعمل الرابط حتى :date.',
        'not_you' => 'إذا لم تنشئ حسابًا على Contactfoot ولم تغيّر عنوان بريدك الإلكتروني، فتجاهل هذه الرسالة: لن يحدث شيء دون موافقتك.',
    ],
    // Bell emails (decisions.md 2026-12-30): the important bells also sent by email (App\Services\BellEmails, BellMail).
    'bells' => [
        'generic_update' => 'لديك إشعار جديد على Contactfoot.',
        'generic_message' => 'لديك رسالة جديدة على Contactfoot.',
        'open' => 'افتح على Contactfoot',
        'open_message' => 'اقرأ وردّ على Contactfoot',
        'message_safety' => 'حفاظًا على سلامتك، الرسالة نفسها ليست في هذا البريد: اقرأها على Contactfoot.',
        'why_updates' => 'تصلك هذه الرسالة لأن «التحديثات المهمة» مفعّلة في الإعدادات › رسائل البريد.',
        'why_messages' => 'تصلك هذه الرسالة لأن «الرسائل الجديدة» مفعّلة في الإعدادات › رسائل البريد (بحد أقصى رسالة واحدة لكل محادثة كل :hours ساعات).',
        'stop_updates' => 'إيقاف رسائل البريد عن التحديثات المهمة',
        'stop_messages' => 'إيقاف رسائل البريد عن الرسائل الجديدة',
        'settings' => 'تغيير اختيارات البريد',
    ],
];
