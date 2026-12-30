<?php

// Link previews of the public player card (/card/{token}, PlayerCardController::meta) and the Coach CV (/cv/{token}, CoachCvController::meta: cv_description, coach positions): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Contactfoot 球员卡',
    'cv_description' => 'Contactfoot 上的教练简历',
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
        'head_coach' => '主教练',
        'assistant_coach' => '助理教练',
        'youth_coach' => '青训教练',
        'goalkeeping_coach' => '守门员教练',
        'fitness_coach' => '体能教练',
        'video_analyst' => '视频分析师',
    ],
];
