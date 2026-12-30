<?php

// Emails sent by the site (part 3a, Q21): the release ships backend/ only, so these texts live here, not in the shared
// locale files. Written by hand (not checked by native speakers yet).
return [
    'footer' => 'Recebe este e-mail da Contactfoot, a plataforma de futebol com clubes verificados. A Contactfoot nunca pede dinheiro para entrar num clube ou num teste.',
    'test' => [
        'subject' => 'E-mail de teste da Contactfoot',
        'body' => 'Este é um e-mail de teste enviado a partir da página de Administração: a Contactfoot consegue enviar e-mails com estas definições.',
    ],
    'guardian' => [
        'subject' => ':name pede-lhe que seja o seu pai, mãe ou tutor na Contactfoot',
        'subject_unnamed' => 'Um jovem jogador pede-lhe que seja o seu pai, mãe ou tutor na Contactfoot',
        'intro' => ':name, um jogador com menos de 18 anos, indicou este endereço de e-mail como o do seu pai, mãe ou tutor legal na Contactfoot.',
        'intro_unnamed' => 'Um jogador com menos de 18 anos indicou este endereço de e-mail como o do seu pai, mãe ou tutor legal na Contactfoot.',
        'how' => 'Se é o pai, a mãe ou o tutor legal e tem 18 anos ou mais, abra a ligação abaixo e inicie sessão, ou crie uma conta gratuita, com este endereço de e-mail. Depois aceite ou recuse o pedido em O meu passaporte.',
        'button' => 'Responder ao pedido',
        'expires' => 'A ligação funciona até :date.',
        'not_you' => 'Se não é o pai, a mãe ou o tutor deste jogador, ignore este e-mail: nada acontece sem si.',
    ],
    // Email check (Q21, decisions.md 2026-12-30): the link that confirms a new account's or a changed address.
    'email_check' => [
        'subject' => 'Confirme o seu endereço de e-mail na Contactfoot',
        'intro' => 'Abra a ligação abaixo para confirmar que este endereço de e-mail é o da sua conta Contactfoot.',
        'button' => 'Confirmar o meu endereço de e-mail',
        'expires' => 'A ligação funciona até :date.',
        'not_you' => 'Se não criou uma conta Contactfoot nem mudou o seu endereço de e-mail, ignore este e-mail: nada acontece sem si.',
    ],
    // Bell emails (decisions.md 2026-12-30): the important bells also sent by email (App\Services\BellEmails, BellMail).
    'bells' => [
        'generic_update' => 'Tem uma nova notificação na Contactfoot.',
        'generic_message' => 'Tem uma nova mensagem na Contactfoot.',
        'open' => 'Abrir na Contactfoot',
        'open_message' => 'Ler e responder na Contactfoot',
        'message_safety' => 'Para sua segurança, a mensagem em si não está neste e-mail: leia-a na Contactfoot.',
        'why_updates' => 'Recebe este e-mail porque «Novidades importantes» está ativado em Definições › E-mails.',
        'why_messages' => 'Recebe este e-mail porque «Novas mensagens» está ativado em Definições › E-mails (no máximo um e-mail por conversa a cada :hours horas).',
        'stop_updates' => 'Deixar de receber e-mails sobre novidades importantes',
        'stop_messages' => 'Deixar de receber e-mails sobre novas mensagens',
        'settings' => 'Alterar as minhas escolhas de e-mail',
    ],
    // Email change (decisions.md 2026-12-30): told to the OLD address (App\Services\OldAddressNotice, EmailChangedMail).
    'email_changed' => [
        'subject' => 'O endereço de e-mail da sua conta Contactfoot foi alterado',
        'intro' => 'O endereço de e-mail da sua conta Contactfoot foi alterado para :address em :date.',
        'if_you' => 'Se foi você que fez a alteração, não precisa de fazer nada: a Contactfoot passa a escrever apenas para o novo endereço.',
        'not_you' => 'Se não foi você, outra pessoa pode estar a usar a sua conta. Contacte já a equipa Contactfoot: uma reposição da palavra-passe iria agora para o novo endereço.',
        'contact' => 'Contactar a equipa Contactfoot',
        'still_in' => 'Se ainda consegue iniciar sessão: altere a sua palavra-passe e volte a pôr o seu endereço nas Definições.',
        'password' => 'Alterar a minha palavra-passe',
    ],
];
