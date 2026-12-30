@extends('mail.layout')
@section('body')
<p style="margin:0 0 12px">{{ __('mails.email_changed.intro', ['address' => $masked, 'date' => $date]) }}</p>
<p style="margin:0 0 12px">{{ __('mails.email_changed.if_you') }}</p>
<p style="margin:0 0 12px;font-weight:bold">{{ __('mails.email_changed.not_you') }}</p>
<p style="margin:0 0 16px"><a href="{{ $contact }}" style="display:inline-block;background:#0b5d3b;color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 18px;border-radius:10px">{{ __('mails.email_changed.contact') }}</a></p>
<p style="margin:0">{{ __('mails.email_changed.still_in') }} <a href="{{ $password }}" style="color:#0b5d3b;font-weight:bold">{{ __('mails.email_changed.password') }}</a></p>
@endsection
