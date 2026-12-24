{!! $childName === null ? __('mails.guardian.intro_unnamed') : __('mails.guardian.intro', ['name' => $childName]) !!}

{!! __('mails.guardian.how') !!}

{!! $link !!}

{!! __('mails.guardian.expires', ['date' => $until]) !!}

{!! __('mails.guardian.not_you') !!}

{!! __('mails.footer') !!}
