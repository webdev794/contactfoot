<?php

// Link previews of the public player card (/card/{token}, Open Graph tags, PlayerCardController::meta): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'بطاقة لاعب على Contactfoot',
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
    ],
];
