<?php

// Link previews of the public player card (/card/{token}, Open Graph tags, PlayerCardController::meta): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Contactfoot 球员卡',
    'positions' => [
        'goalkeeper' => '守门员',
        'centre_back' => '中后卫',
        'right_back' => '右后卫',
        'left_back' => '左后卫',
        'defensive_midfielder' => '后腰',
        'central_midfielder' => '中场核心',
        'midfielder' => '中场',
        'attacking_midfielder' => '攻击型中场',
        'winger' => '边锋',
        'striker' => '前锋',
    ],
];
