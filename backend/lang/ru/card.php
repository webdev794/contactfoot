<?php

// Link previews of the public player card (/card/{token}, PlayerCardController::meta) and the Coach CV (/cv/{token}, CoachCvController::meta: cv_description, coach positions): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Карточка игрока на Contactfoot',
    'cv_description' => 'Резюме тренера на Contactfoot',
    'positions' => [
        'goalkeeper' => 'Вратарь',
        'centre_back' => 'Центральный защитник',
        'right_back' => 'Правый защитник',
        'left_back' => 'Левый защитник',
        'defensive_midfielder' => 'Опорный полузащитник',
        'central_midfielder' => 'Центральный полузащитник',
        'midfielder' => 'Полузащитник',
        'attacking_midfielder' => 'Атакующий полузащитник',
        'winger' => 'Вингер',
        'striker' => 'Нападающий',
        'head_coach' => 'Главный тренер',
        'assistant_coach' => 'Помощник тренера',
        'youth_coach' => 'Детский тренер',
        'goalkeeping_coach' => 'Тренер вратарей',
        'fitness_coach' => 'Тренер по физподготовке',
        'video_analyst' => 'Видеоаналитик',
    ],
];
