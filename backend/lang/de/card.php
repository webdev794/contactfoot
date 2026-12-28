<?php

// Link previews of the public player card (/card/{token}, Open Graph tags, PlayerCardController::meta): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Spielerkarte auf Contactfoot',
    'positions' => [
        'goalkeeper' => 'Torwart',
        'centre_back' => 'Innenverteidiger',
        'right_back' => 'Rechtsverteidiger',
        'left_back' => 'Linksverteidiger',
        'defensive_midfielder' => 'Defensiver Mittelfeldspieler',
        'central_midfielder' => 'Zentraler Mittelfeldspieler',
        'midfielder' => 'Mittelfeldspieler',
        'attacking_midfielder' => 'Offensiver Mittelfeldspieler',
        'winger' => 'Flügelspieler',
        'striker' => 'Stürmer',
    ],
];
