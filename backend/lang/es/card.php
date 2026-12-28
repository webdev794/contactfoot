<?php

// Link previews of the public player card (/card/{token}, Open Graph tags, PlayerCardController::meta): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Tarjeta de jugador en Contactfoot',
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
    ],
];
