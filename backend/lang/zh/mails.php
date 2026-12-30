<?php

// Emails sent by the site (part 3a, Q21): the release ships backend/ only, so these texts live here, not in the shared
// locale files. Written by hand (not checked by native speakers yet).
return [
    'footer' => '这封邮件来自 Contactfoot，一个与已认证俱乐部对接的足球平台。Contactfoot 从不为加入俱乐部或参加试训收取费用。',
    'test' => [
        'subject' => 'Contactfoot 测试邮件',
        'body' => '这是从管理页面发送的测试邮件：Contactfoot 可以使用这些设置发送邮件。',
    ],
    'guardian' => [
        'subject' => ':name 请您在 Contactfoot 上担任其父母或监护人',
        'subject_unnamed' => '一名年轻球员请您在 Contactfoot 上担任其父母或监护人',
        'intro' => '未满 18 岁的球员 :name 在 Contactfoot 上把这个邮箱地址填写为其父母或法定监护人的邮箱。',
        'intro_unnamed' => '一名未满 18 岁的球员在 Contactfoot 上把这个邮箱地址填写为其父母或法定监护人的邮箱。',
        'how' => '如果您是其父母或法定监护人且年满 18 岁，请打开下面的链接，并用这个邮箱地址登录或免费注册账号，然后在“我的护照”中接受或拒绝该请求。',
        'button' => '回复请求',
        'expires' => '该链接在 :date 之前有效。',
        'not_you' => '如果您不是这名球员的父母或监护人，请忽略这封邮件：没有您的操作，什么都不会发生。',
    ],
    // Email check (Q21, decisions.md 2026-12-30): the link that confirms a new account's or a changed address.
    'email_check' => [
        'subject' => '在 Contactfoot 确认您的电子邮件地址',
        'intro' => '请打开下面的链接，确认此电子邮件地址属于您的 Contactfoot 账号。',
        'button' => '确认我的电子邮件地址',
        'expires' => '链接有效期至 :date。',
        'not_you' => '如果您没有创建 Contactfoot 账号，也没有更改电子邮件地址，请忽略此邮件：没有您的操作，什么都不会发生。',
    ],
    // Bell emails (decisions.md 2026-12-30): the important bells also sent by email (App\Services\BellEmails, BellMail).
    'bells' => [
        'generic_update' => '您在 Contactfoot 上有一条新通知。',
        'generic_message' => '您在 Contactfoot 上有一条新消息。',
        'open' => '在 Contactfoot 上打开',
        'open_message' => '在 Contactfoot 上阅读并回复',
        'message_safety' => '为了您的安全，本邮件不包含消息内容：请在 Contactfoot 上阅读。',
        'why_updates' => '您收到此邮件，是因为“设置 › 电子邮件”中开启了“重要动态”。',
        'why_messages' => '您收到此邮件，是因为“设置 › 电子邮件”中开启了“新消息”（每个对话每 :hours 小时最多一封邮件）。',
        'stop_updates' => '停止接收重要动态邮件',
        'stop_messages' => '停止接收新消息邮件',
        'settings' => '更改我的邮件设置',
    ],
    // Email change (decisions.md 2026-12-30): told to the OLD address (App\Services\OldAddressNotice, EmailChangedMail).
    'email_changed' => [
        'subject' => '您的 Contactfoot 账号电子邮件地址已更改',
        'intro' => '您的 Contactfoot 账号电子邮件地址已于 :date 更改为 :address。',
        'if_you' => '如果是您本人更改的，无需任何操作：Contactfoot 今后只会发送邮件到新地址。',
        'not_you' => '如果不是您本人操作，可能有其他人在使用您的账号。请立即联系 Contactfoot 团队：现在重置密码的链接会发送到新地址。',
        'contact' => '联系 Contactfoot 团队',
        'still_in' => '如果您仍能登录：请更改密码，并在设置中改回您的地址。',
        'password' => '更改我的密码',
    ],
];
