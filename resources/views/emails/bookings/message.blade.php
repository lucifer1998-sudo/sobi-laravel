{{--
    One layout for every booking email, guest or staff. The Mailable passes
    plain text; nothing here is rendered as HTML except line breaks.

    $badge, $heading: short strings. $paragraphs: list of strings.
    $details: [label => value]. $button: ['url' => ..., 'label' => ...] or null.
    $footnote: string or null.
--}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light">
<title>{{ $heading }}</title>
</head>
<body style="margin:0; padding:0; background-color:#fbeff0;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#fbeff0;">
    <tr>
      <td align="center" style="padding:32px 16px;">
        <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px; max-width:600px; background-color:#ffffff; border-radius:16px; overflow:hidden;">

          <tr>
            <td align="center" style="padding:32px 24px 24px 24px;">
              <img src="{{ $message->embed(public_path('assets/images/logo/sobi_logo.png')) }}" width="96" height="38" alt="Sobi" style="display:block; width:96px; height:38px; border:0;">
            </td>
          </tr>
          <tr>
            <td style="padding:0 24px;">
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                <tr><td style="border-top:1px solid #dddddd; font-size:0; line-height:0;">&nbsp;</td></tr>
              </table>
            </td>
          </tr>

          <tr>
            <td style="padding:28px 32px 8px 32px;">
              @if ($badge)
                <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                  <tr>
                    <td style="background-color:#fbeff0; border-radius:999px; padding:6px 14px;">
                      <span style="font-family:Arial, Helvetica, sans-serif; font-weight:700; font-size:11px; letter-spacing:0.5px; text-transform:uppercase; color:#c31d2c;">{{ $badge }}</span>
                    </td>
                  </tr>
                </table>
                <div style="height:14px; line-height:14px; font-size:0;">&nbsp;</div>
              @endif
              <span style="font-family:Arial, Helvetica, sans-serif; font-weight:700; font-size:22px; color:#111827;">{{ $heading }}</span>
            </td>
          </tr>

          @foreach ($paragraphs as $paragraph)
            <tr>
              <td style="padding:10px 32px 0 32px;">
                <span style="font-family:Arial, Helvetica, sans-serif; font-size:14px; line-height:1.6; color:#374151;">{!! nl2br(e($paragraph)) !!}</span>
              </td>
            </tr>
          @endforeach

          @if (! empty($details))
            <tr>
              <td style="padding:20px 32px 0 32px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #d3d3d3; border-radius:10px;">
                  @foreach ($details as $label => $value)
                    <tr>
                      <td style="padding:12px 20px; {{ $loop->last ? '' : 'border-bottom:1px solid #eeeeee;' }}">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                          <tr>
                            <td width="150" valign="top" style="font-family:Arial, Helvetica, sans-serif; font-size:12px; font-weight:600; color:#9ca3af; text-transform:uppercase; letter-spacing:0.3px;">{{ $label }}</td>
                            <td valign="top" style="font-family:Arial, Helvetica, sans-serif; font-size:14px; color:#111827;">{{ $value }}</td>
                          </tr>
                        </table>
                      </td>
                    </tr>
                  @endforeach
                </table>
              </td>
            </tr>
          @endif

          @if ($button)
            <tr>
              <td style="padding:24px 32px 8px 32px;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                  <tr>
                    <td style="background-color:#c31d2c; border-radius:999px;">
                      <a href="{{ $button['url'] }}" style="display:inline-block; padding:12px 28px; font-family:Arial, Helvetica, sans-serif; font-size:14px; font-weight:700; color:#ffffff; text-decoration:none;">{{ $button['label'] }}</a>
                    </td>
                  </tr>
                </table>
              </td>
            </tr>
          @endif

          @if ($footnote)
            <tr>
              <td style="padding:16px 32px 0 32px;">
                <span style="font-family:Arial, Helvetica, sans-serif; font-size:12px; line-height:1.6; color:#6b7280;">{{ $footnote }}</span>
              </td>
            </tr>
          @endif

          <tr>
            <td style="padding:28px 32px 32px 32px;">
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                <tr><td style="border-top:1px solid #dddddd; font-size:0; line-height:0;">&nbsp;</td></tr>
              </table>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
