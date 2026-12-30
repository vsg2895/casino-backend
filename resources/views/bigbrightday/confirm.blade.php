@extends('bigbrightday._layout', ['title' => 'Confirm your event emails'])

@section('body')
    <h1 style="margin:0 0 16px;font-size:24px;line-height:1.15;">One press and you are on the list</h1>

    <p style="margin:0 0 18px;">
        Somebody — we hope you — asked for Big Bright Day event emails at this address.
        Press the button to confirm it. Until you do, we will not send you anything else.
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 22px;">
        <tr><td style="background:#d02145;border-radius:99px;">
            <a href="{{ $verifyUrl }}" style="display:inline-block;padding:14px 28px;color:#ffffff;font-size:17px;font-weight:bold;text-decoration:none;">Confirm my subscription</a>
        </td></tr>
    </table>

    @if (! empty($interests))
        <p style="margin:0 0 18px;font-size:15px;">
            You chose to hear about: <strong>{{ implode(', ', $interests) }}</strong>.
        </p>
    @endif

    {{--
        The sentence they actually ticked, shown back to them. It is the record
        this company keeps, and a person should be able to read what they are
        said to have agreed to.
    --}}
    @if (! empty($consentText))
        <p style="margin:0 0 18px;padding:12px 14px;background:#fff1bf;border-radius:10px;font-size:14px;">
            “{{ $consentText }}”
        </p>
    @endif

    <p style="margin:0 0 6px;font-size:14px;color:#5a4b78;">
        This link works for {{ $ttlDays }} days. If you did not ask for this, ignore this
        email — without that press, nothing further is sent.
    </p>
@endsection
