<?php

// Link previews of the public player card (/card/{token}, PlayerCardController::meta) and the Coach CV (/cv/{token}, CoachCvController::meta: cv_description, coach positions): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'بطاقة لاعب على Contactfoot',
    'cv_description' => 'السيرة الذاتية للمدرب على Contactfoot',
    'positions' => [
        'goalkeeper' => 'حارس مرمى',
        'centre_back' => 'قلب دفاع',
        'right_back' => 'ظهير أيمن',
        'left_back' => 'ظهير أيسر',
        'defensive_midfielder' => 'لاعب وسط دفاعي',
        'central_midfielder' => 'لاعب وسط مركزي',
        'midfielder' => 'لاعب وسط',
        'attacking_midfielder' => 'لاعب وسط هجومي',
        'winger' => 'جناح',
        'striker' => 'مهاجم',
        'head_coach' => 'المدرب الرئيسي',
        'assistant_coach' => 'مدرب مساعد',
        'youth_coach' => 'مدرب الفئات السنية',
        'goalkeeping_coach' => 'مدرب حراس المرمى',
        'fitness_coach' => 'مدرب لياقة',
        'video_analyst' => 'محلل فيديو',
    ],
];
