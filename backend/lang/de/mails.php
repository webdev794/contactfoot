<?php

// Emails sent by the site (part 3a, Q21): the release ships backend/ only, so these texts live here, not in the shared
// locale files. Written by hand (not checked by native speakers yet).
return [
    'footer' => 'Sie erhalten diese E-Mail von Contactfoot, der Fußballplattform mit geprüften Vereinen. Contactfoot verlangt nie Geld für einen Verein oder ein Probetraining.',
    'test' => [
        'subject' => 'Test-E-Mail von Contactfoot',
        'body' => 'Dies ist eine Test-E-Mail von der Seite Administration: Contactfoot kann mit diesen Einstellungen E-Mails senden.',
    ],
    'guardian' => [
        'subject' => ':name bittet Sie, auf Contactfoot Elternteil oder Vormund zu sein',
        'subject_unnamed' => 'Ein junger Spieler bittet Sie, auf Contactfoot Elternteil oder Vormund zu sein',
        'intro' => ':name, ein Spieler unter 18, hat diese E-Mail-Adresse auf Contactfoot als die seines Elternteils oder gesetzlichen Vormunds angegeben.',
        'intro_unnamed' => 'Ein Spieler unter 18 hat diese E-Mail-Adresse auf Contactfoot als die seines Elternteils oder gesetzlichen Vormunds angegeben.',
        'how' => 'Wenn Sie Elternteil oder gesetzlicher Vormund und mindestens 18 Jahre alt sind, öffnen Sie den Link unten und melden Sie sich mit dieser E-Mail-Adresse an oder erstellen Sie damit ein kostenloses Konto. Nehmen Sie die Anfrage dann unter Mein Pass an oder lehnen Sie sie ab.',
        'button' => 'Auf die Anfrage antworten',
        'expires' => 'Der Link gilt bis :date.',
        'not_you' => 'Wenn Sie nicht Elternteil oder Vormund dieses Spielers sind, ignorieren Sie diese E-Mail: Ohne Sie passiert nichts.',
    ],
];
