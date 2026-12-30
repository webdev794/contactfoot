@extends('mail.layout')
@section('body')
<p style="margin:0 0 16px">{{ $text }}</p>
@if ($kind === 'messages')
<p style="margin:0 0 16px">{{ __('mails.bells.message_safety') }}</p>
@endif
<p style="margin:0 0 16px"><a href="{{ $link }}" style="display:inline-block;background:#0b5d3b;color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 18px;border-radius:10px">{{ __($kind === 'messages' ? 'mails.bells.open_message' : 'mails.bells.open') }}</a></p>
<p style="margin:16px 0 0;font-size:13px;color:#5b6b63">{{ __($kind === 'messages' ? 'mails.bells.why_messages' : 'mails.bells.why_updates', ['hours' => \App\Services\BellEmails::MESSAGE_HOURS]) }}
<a href="{{ $unsubscribe }}" style="color:#0b5d3b">{{ __($kind === 'messages' ? 'mails.bells.stop_messages' : 'mails.bells.stop_updates') }}</a> ·
<a href="{{ $settings }}" style="color:#0b5d3b">{{ __('mails.bells.settings') }}</a></p>
@endsection
