{{--
    The signed condition statement, rendered by dompdf: plain tables and
    inline styles only. $image turns a stored file into a data URI.
--}}
@php
    use App\Models\ConditionStatementTemplate as Template;
    $statusLabels = ['good' => 'Good', 'needs_attention' => 'Needs attention', 'damaged' => 'Damaged'];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1e2939; }
    h1 { font-size: 18px; margin: 0 0 4px 0; }
    h2 { font-size: 13px; margin: 18px 0 6px 0; border-bottom: 1px solid #dddddd; padding-bottom: 3px; }
    table { width: 100%; border-collapse: collapse; }
    td, th { padding: 4px 6px; vertical-align: top; text-align: left; }
    .items td { border-bottom: 1px solid #eeeeee; }
    .muted { color: #6a7282; }
    .flag { color: #c31d2c; font-weight: bold; }
    .photo { width: 120px; margin: 4px 4px 0 0; }
    .signature { height: 60px; }
    .logo { width: 96px; height: 38px; margin-bottom: 14px; }
</style>
</head>
<body>
    <img class="logo" src="{{ $logo }}" alt="Sobi">
    <h1>Apartment condition statement</h1>
    <p class="muted">{{ $booking->property->name }} · Booking {{ $booking->reference }}</p>

    <table>
        <tr><th>Guest</th><td>{{ $booking->guest_name }}</td><th>Stay</th><td>{{ $booking->check_in->format('M j, Y') }} to {{ $booking->check_out->format('M j, Y') }}</td></tr>
        <tr><th>Inspection date</th><td>{{ $statement->inspection_date?->format('M j, Y') }}</td><th>Submitted</th><td>{{ $statement->submitted_at?->format('M j, Y, g:i A') }}</td></tr>
    </table>

    @foreach ($statement->rooms as $room)
        <h2>{{ Template::roomName($room) }}</h2>
        <table class="items">
            @foreach ($room['items'] as $item)
                @php($answer = $statement->answers[$room['id']][$item['id']] ?? [])
                <tr>
                    <td style="width: 40%">{{ Template::itemName($item) }}</td>
                    <td style="width: 20%" class="{{ ($answer['status'] ?? 'good') === 'good' ? '' : 'flag' }}">{{ $statusLabels[$answer['status'] ?? ''] ?? '' }}</td>
                    <td>
                        {{ $answer['note'] ?? '' }}
                        @foreach ($answer['photos'] ?? [] as $photo)
                            @if ($src = $image($photo))
                                <br><img class="photo" src="{{ $src }}">
                            @endif
                        @endforeach
                    </td>
                </tr>
            @endforeach
        </table>
    @endforeach

    @if ($statement->comments)
        <h2>Comments</h2>
        <p>{!! nl2br(e($statement->comments)) !!}</p>
    @endif

    <h2>Acknowledgment</h2>
    <p>{{ $statement->acknowledgment ?: __('emails.condition.acknowledgment', [], 'en') }}</p>

    <h2>Signatures</h2>
    <table>
        <tr>
            <td style="width: 50%">
                @if ($src = $image($statement->guest_signature_path))<img class="signature" src="{{ $src }}"><br>@endif
                {{ $booking->guest_name }}, guest · {{ $statement->submitted_at?->format('M j, Y') }}
            </td>
            <td>
                @if ($src = $image($statement->staff_signature_path))<img class="signature" src="{{ $src }}"><br>@endif
                {{ $statement->signer?->name }}, for Sobi · {{ $statement->signed_at?->format('M j, Y') }}
            </td>
        </tr>
    </table>
</body>
</html>
