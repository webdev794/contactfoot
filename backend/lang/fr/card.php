<?php

// Link previews of the public player card (/card/{token}, Open Graph tags, PlayerCardController::meta): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Carte joueur sur Contactfoot',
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
    ],
];
