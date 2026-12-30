{!! $text !!}

@if ($kind === 'messages')
{!! __('mails.bells.message_safety') !!}

@endif
{!! __($kind === 'messages' ? 'mails.bells.open_message' : 'mails.bells.open') !!}: {!! $link !!}

{!! __($kind === 'messages' ? 'mails.bells.why_messages' : 'mails.bells.why_updates', ['hours' => \App\Services\BellEmails::MESSAGE_HOURS]) !!}

{!! __($kind === 'messages' ? 'mails.bells.stop_messages' : 'mails.bells.stop_updates') !!}: {!! $unsubscribe !!}

{!! __('mails.bells.settings') !!}: {!! $settings !!}

{!! __('mails.footer') !!}
