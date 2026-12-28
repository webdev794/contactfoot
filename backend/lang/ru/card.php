<?php

// Link previews of the public player card (/card/{token}, Open Graph tags, PlayerCardController::meta): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Карточка игрока на Contactfoot',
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
    ],
];
