@extends('mail.layout')
@section('body')
<p style="margin:0 0 12px">{{ __('mails.email_check.intro') }}</p>
<p style="margin:0 0 16px"><a href="{{ $link }}" style="display:inline-block;background:#0b5d3b;color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 18px;border-radius:10px">{{ __('mails.email_check.button') }}</a></p>
<p style="margin:0 0 12px;font-size:14px;color:#5b6b63;word-break:break-all">{{ $link }}</p>
<p style="margin:0 0 12px">{{ __('mails.email_check.expires', ['date' => $until]) }}</p>
<p style="margin:0">{{ __('mails.email_check.not_you') }}</p>
@endsection
