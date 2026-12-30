<?php

// Link previews of the public player card (/card/{token}, PlayerCardController::meta) and the Coach CV (/cv/{token}, CoachCvController::meta: cv_description, coach positions): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Tarjeta de jugador en Contactfoot',
    'cv_description' => 'CV de entrenador en Contactfoot',
    'positions' => [
        'goalkeeper' => 'Portero',
        'centre_back' => 'Defensa central',
        'right_back' => 'Lateral derecho',
        'left_back' => 'Lateral izquierdo',
        'defensive_midfielder' => 'Mediocentro defensivo',
        'central_midfielder' => 'Centrocampista central',
        'midfielder' => 'Centrocampista',
        'attacking_midfielder' => 'Mediapunta',
        'winger' => 'Extremo',
        'striker' => 'Delantero',
        'head_coach' => 'Entrenador principal',
        'assistant_coach' => 'Segundo entrenador',
        'youth_coach' => 'Entrenador de juveniles',
        'goalkeeping_coach' => 'Entrenador de porteros',
        'fitness_coach' => 'Preparador físico',
        'video_analyst' => 'Analista de vídeo',
    ],
];
