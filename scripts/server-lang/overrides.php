<?php

// Contactfoot's wording over Laravel-Lang's (dot keys inside each file). auth.failed / auth.password and the password
// texts follow the site's own sign-in keys (auth_pages.*, spec 56-settings-auth.json); passwords.user and .sent are the
// same neutral text (never tells whether an account uses an address).
$t = [
    'en' => ['Wrong email address or password.', 'The password is incorrect.', 'Too many sign-in attempts. Please try again in :seconds seconds.',
        'If an account uses this email address, a link to choose a new password is on its way.',
        'This link to choose a new password is not valid or has expired. Ask for a new one.',
        'Your password has been changed. You can sign in now.', 'Please wait before trying again.'],
    'fr' => ['Adresse e-mail ou mot de passe incorrect.', 'Le mot de passe est incorrect.', 'Trop de tentatives de connexion. Réessayez dans :seconds secondes.',
        'Si un compte utilise cette adresse e-mail, un lien pour choisir un nouveau mot de passe va lui être envoyé.',
        'Ce lien pour choisir un nouveau mot de passe n\'est pas valide ou a expiré. Demandez-en un nouveau.',
        'Votre mot de passe a été changé. Vous pouvez maintenant vous connecter.', 'Patientez avant de réessayer.'],
    'es' => ['Correo electrónico o contraseña incorrectos.', 'La contraseña es incorrecta.', 'Demasiados intentos de inicio de sesión. Vuelve a intentarlo en :seconds segundos.',
        'Si una cuenta usa esta dirección de correo electrónico, le enviaremos un enlace para elegir una nueva contraseña.',
        'Este enlace para elegir una nueva contraseña no es válido o ha caducado. Pide uno nuevo.',
        'Tu contraseña se ha cambiado. Ya puedes iniciar sesión.', 'Espera antes de volver a intentarlo.'],
    'pt' => ['E-mail ou palavra-passe incorretos.', 'A palavra-passe está incorreta.', 'Demasiadas tentativas de entrar. Tente de novo dentro de :seconds segundos.',
        'Se uma conta usar este endereço de e-mail, vamos enviar-lhe uma ligação para escolher uma nova palavra-passe.',
        'Esta ligação para escolher uma nova palavra-passe não é válida ou expirou. Peça uma nova.',
        'A sua palavra-passe foi alterada. Já pode entrar.', 'Aguarde antes de tentar de novo.'],
    'de' => ['E-Mail-Adresse oder Passwort ist falsch.', 'Das Passwort ist falsch.', 'Zu viele Anmeldeversuche. Bitte versuchen Sie es in :seconds Sekunden erneut.',
        'Wenn ein Konto diese E-Mail-Adresse verwendet, erhält es einen Link zum Festlegen eines neuen Passworts.',
        'Dieser Link zum Festlegen eines neuen Passworts ist ungültig oder abgelaufen. Fordern Sie einen neuen an.',
        'Ihr Passwort wurde geändert. Sie können sich jetzt anmelden.', 'Bitte warten Sie, bevor Sie es erneut versuchen.'],
    'ru' => ['Неверный адрес электронной почты или пароль.', 'Неверный пароль.', 'Слишком много попыток входа. Попробуйте снова через :seconds сек.',
        'Если этот адрес электронной почты используется в аккаунте, на него придёт ссылка для выбора нового пароля.',
        'Эта ссылка для выбора нового пароля недействительна или устарела. Запросите новую.',
        'Пароль изменён. Теперь вы можете войти.', 'Подождите, прежде чем повторить попытку.'],
    'zh' => ['电子邮件地址或密码错误。', '密码不正确。', '登录尝试次数过多。请在 :seconds 秒后再试。',
        '如果有账户使用此电子邮件地址，我们会向其发送设置新密码的链接。',
        '此设置新密码的链接无效或已过期。请重新申请。',
        '您的密码已更改。现在可以登录了。', '请稍候再试。'],
    'ar' => ['البريد الإلكتروني أو كلمة المرور غير صحيحة.', 'كلمة المرور غير صحيحة.', 'محاولات تسجيل دخول كثيرة جدًا. حاول مرة أخرى بعد :seconds ثانية.',
        'إذا كان هناك حساب يستخدم عنوان البريد الإلكتروني هذا، فسيصله رابط لاختيار كلمة مرور جديدة.',
        'رابط اختيار كلمة مرور جديدة هذا غير صالح أو منتهي الصلاحية. اطلب رابطًا جديدًا.',
        'تم تغيير كلمة المرور. يمكنك تسجيل الدخول الآن.', 'الرجاء الانتظار قبل إعادة المحاولة.'],
];
$out = [];
foreach ($t as $lang => [$failed, $password, $throttle, $neutral, $token, $reset, $throttled]) {
    $out[$lang]['auth'] = ['failed' => $failed, 'password' => $password, 'throttle' => $throttle];
    $out[$lang]['passwords'] = ['sent' => $neutral, 'user' => $neutral, 'token' => $token, 'reset' => $reset, 'throttled' => $throttled];
}
$out['es']['validation'] = [
    'password.letters' => 'El campo :attribute debe contener al menos una letra.',
    'password.mixed' => 'El campo :attribute debe contener al menos una letra mayúscula y una minúscula.',
    'password.numbers' => 'El campo :attribute debe contener al menos un número.',
    'password.symbols' => 'El campo :attribute debe contener al menos un símbolo.',
    'password.uncompromised' => 'El :attribute indicado ha aparecido en una filtración de datos. Elige otro.',
];
$out['zh']['validation'] = [
    'email' => ':attribute 必须是有效的电子邮件地址。',
    'in' => ':attribute 的值无效。',
];
$out['fr']['json'] = ['Content Too Large' => 'Contenu trop volumineux'];
$out['es']['json'] = ['Content Too Large' => 'Contenido demasiado grande'];
$out['pt']['json'] = ['Content Too Large' => 'Conteúdo demasiado grande'];
$out['de']['json'] = ['Content Too Large' => 'Inhalt zu groß'];
$out['ru']['json'] = ['Content Too Large' => 'Слишком большой объём данных'];
$out['zh']['json'] = ['Content Too Large' => '内容过大'];
$out['ar']['json'] = ['Content Too Large' => 'المحتوى كبير جدًا', "If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\ninto your web browser:" => "إذا لم يعمل الزر \":actionText\"، انسخ الرابط أدناه\nوالصقه في متصفح الويب:"];

$out['de']['validation'] = [
    'enum' => 'Der gewählte Wert für :attribute ist ungültig.',
    'mac_address' => ':Attribute muss eine gültige MAC-Adresse sein.',
    'required_array_keys' => ':Attribute muss Einträge enthalten für: :values.',
];
$out['ar']['validation'] = [
    'mimes' => 'يجب أن يكون حقل :attribute ملفًا من نوع: :values.',
    'mimetypes' => 'يجب أن يكون حقل :attribute ملفًا من نوع: :values.',
];

return $out;
