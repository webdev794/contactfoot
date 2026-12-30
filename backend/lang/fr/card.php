<?php

// Link previews of the public player card (/card/{token}, PlayerCardController::meta) and the Coach CV (/cv/{token}, CoachCvController::meta: cv_description, coach positions): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Carte joueur sur Contactfoot',
    'cv_description' => 'CV de coach sur Contactfoot',
    'positions' => [
        'goalkeeper' => 'Gardien',
        'centre_back' => 'Défenseur central',
        'right_back' => 'Latéral droit',
        'left_back' => 'Latéral gauche',
        'defensive_midfielder' => 'Milieu défensif',
        'central_midfielder' => 'Milieu central',
        'midfielder' => 'Milieu de terrain',
        'attacking_midfielder' => 'Milieu offensif',
        'winger' => 'Ailier',
        'striker' => 'Attaquant',
        'head_coach' => 'Entraîneur principal',
        'assistant_coach' => 'Entraîneur adjoint',
        'youth_coach' => 'Entraîneur des jeunes',
        'goalkeeping_coach' => 'Entraîneur des gardiens',
        'fitness_coach' => 'Préparateur physique',
        'video_analyst' => 'Analyste vidéo',
    ],
];
