<?php

// Link previews of the public player card (/card/{token}, Open Graph tags, PlayerCardController::meta): the release ships
// backend/ only, so these texts live here. The position names are the shared locale files' (positions.*), kept equal by
// PlayerCardTest. Written by hand (not checked by native speakers yet).
return [
    'title' => ':name – :position',
    'description' => 'Cartão de jogador no Contactfoot',
    'positions' => [
        'goalkeeper' => 'Guarda-redes',
        'centre_back' => 'Defesa central',
        'right_back' => 'Lateral direito',
        'left_back' => 'Lateral esquerdo',
        'defensive_midfielder' => 'Médio defensivo',
        'central_midfielder' => 'Médio centro',
        'midfielder' => 'Médio',
        'attacking_midfielder' => 'Médio ofensivo',
        'winger' => 'Extremo',
        'striker' => 'Avançado',
    ],
];
