<?php

// Link previews of the public player card (/card/{token}, PlayerCardController::meta) and the Coach CV (/cv/{token}, CoachCvController::meta: cv_description, coach positions): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Spielerkarte auf Contactfoot',
    'cv_description' => 'Trainer-Lebenslauf auf Contactfoot',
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
        'head_coach' => 'Cheftrainer',
        'assistant_coach' => 'Co-Trainer',
        'youth_coach' => 'Jugendtrainer',
        'goalkeeping_coach' => 'Torwarttrainer',
        'fitness_coach' => 'Athletiktrainer',
        'video_analyst' => 'Videoanalyst',
    ],
];
