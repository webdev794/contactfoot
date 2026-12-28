<?php

// Link previews of the public player card (/card/{token}, Open Graph tags, PlayerCardController::meta): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Player card on Contactfoot',
    'positions' => [
        'goalkeeper' => 'Goalkeeper',
        'centre_back' => 'Centre-back',
        'right_back' => 'Right-back',
        'left_back' => 'Left-back',
        'defensive_midfielder' => 'Defensive midfielder',
        'central_midfielder' => 'Central midfielder',
        'midfielder' => 'Midfielder',
        'attacking_midfielder' => 'Attacking midfielder',
        'winger' => 'Winger',
        'striker' => 'Striker',
    ],
];
