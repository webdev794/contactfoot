<?php

/*
| My space › Training: right answer (0-based option index) of each lesson's quiz.
| Server only (B46): the lesson codes live in packages/shared/src/codes/training_lessons.json, which the
| website's JavaScript bundles, so the answers must never be added there.
| Every code of training_lessons.json needs an answer here (checked by tests/Feature/TrainingTest.php).
*/

return [
    'answers' => [
        'football_cv' => 0,
        'scouting_video' => 1,
        'spot_a_scam' => 1,
        'succeed_at_trial' => 1,
        'understand_contract' => 1,
        'recover_like_a_pro' => 1,
    ],
];
