@extends('bigbrightday._layout', ['title' => $event->title])

@section('body')
    <p style="margin:0 0 10px;font-size:14px;font-weight:bold;color:#d02145;text-transform:uppercase;letter-spacing:.06em;">{{ $lead }}</p>

    <h1 style="margin:0 0 16px;font-size:24px;line-height:1.15;">{{ $event->title }}</h1>

    <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 18px;">
        <tr><td style="background:#ffcb2e;border-radius:12px;padding:12px 18px;font-size:16px;font-weight:bold;">
            {{ $event->starts_at->format('D j M Y, H:i') }}
        </td></tr>
    </table>

    {{-- "venue to be confirmed" is the design's own wording for a date with no
         room booked yet, and is said rather than left blank. --}}
    <p style="margin:0 0 18px;font-size:15px;">
        {{ $event->type }} · {{ $event->venue ?: 'venue to be confirmed' }}
    </p>

    @if (! empty($event->description))
        <p style="margin:0 0 22px;">{{ $event->description }}</p>
    @endif

    <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 20px;">
        <tr><td style="background:#2a1747;border-radius:99px;">
            <a href="{{ $eventUrl }}" style="display:inline-block;padding:14px 28px;color:#ffffff;font-size:17px;font-weight:bold;text-decoration:none;">See the details</a>
        </td></tr>
    </table>
@endsection
