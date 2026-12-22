<?php

/*
| Data › "My estimated value" (/value): the figures of the rule-based estimate (App\Services\EstimatedValue). Not AI (Q15).
|
| PLACEHOLDERS (notes/work_done.md, temporary wording list; client question in notes/requirements.md section 8):
| the base values per league level are the prototype's figures (contactfoot-prototype-2026-12-14.html, VLEV), not
| market data. Change them here only: nothing else in the code holds them.
*/

return [
    // Base value in euros of a player at each league level (code list value_league_levels), before the factors.
    'base_eur' => [
        'local_amateur' => 8000,
        'african_second_tier' => 30000,
        'african_top_flight' => 90000,
        'europe_second_tier' => 300000,
        'europe_top_flight' => 1200000,
    ],

    // Fixed parity of the CFA franc (XOF and XAF): 1 euro = 655.957 F. Not a market rate: it never changes.
    'eur_to_xof' => 655.957,
];
