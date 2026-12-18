<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
    <title>{{ config('brand.name') }}</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
</head>
<body style="margin: 0; padding: 0; background-color: {{ config('brand.color_tint') }}; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">

<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background-color: {{ config('brand.color_tint') }};">
<tr>
<td align="center" style="padding: 40px 0;">
<table width="570" cellpadding="0" cellspacing="0" role="presentation" style="max-width: 570px; width: 100%;">

    {{-- Header --}}
    <tr>
    <td style="background: linear-gradient(135deg, {{ config('brand.color') }} 0%, {{ config('brand.color_mid') }} 50%, {{ config('brand.color_light') }} 100%); padding: 30px 0; text-align: center; border-radius: 8px 8px 0 0;">
        <table cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;" role="presentation">
        <tr>
            <td style="vertical-align: middle;">
                <span style="color: #ffffff; font-size: 24px; font-weight: 700; letter-spacing: -0.5px;">{{ config('brand.name') }}</span>
            </td>
        </tr>
        </table>
    </td>
    </tr>

    {{-- Body --}}
    <tr>
    <td style="background-color: #ffffff; padding: 32px 40px; border-left: 1px solid #e2e8f0; border-right: 1px solid #e2e8f0;">

        <h2 style="margin: 0 0 20px; color: #0f172a; font-size: 20px; font-weight: 600;">Organization Deactivated</h2>

        <p style="margin: 0 0 16px; color: #334155; font-size: 15px; line-height: 1.6;">Hello {{ $ownerName }},</p>

        <p style="margin: 0 0 24px; color: #334155; font-size: 15px; line-height: 1.6;">
            Your organization <strong>{{ $tenantName }}</strong> has been deactivated by the {{ config('brand.name') }} admin team.
        </p>

        {{-- Info box --}}
        <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background-color: {{ config('brand.color_tint') }}; border-radius: 8px; border: 1px solid {{ config('brand.color_tint') }}; margin-bottom: 24px;">
        <tr>
            <td style="padding: 20px;">
                <span style="color: {{ config('brand.color') }}; font-size: 14px; font-weight: 600; display: block; margin-bottom: 8px;">What this means:</span>
                <table width="100%" cellpadding="0" cellspacing="0" role="presentation">
                <tr>
                    <td style="padding-bottom: 6px; color: #334155; font-size: 14px; line-height: 1.5;">
                        &bull; All users will be unable to access the organization
                    </td>
                </tr>
                <tr>
                    <td style="color: #334155; font-size: 14px; line-height: 1.5;">
                        &bull; Your data is preserved and will be available if the organization is reactivated
                    </td>
                </tr>
                </table>
            </td>
        </tr>
        </table>

        <p style="margin: 0 0 16px; color: #334155; font-size: 15px; line-height: 1.6;">
            If you believe this is a mistake, please contact our support team.
        </p>

        <p style="margin: 0; font-size: 15px;">
            <a href="mailto:{{ config('brand.support_email') }}" style="color: {{ config('brand.color') }}; text-decoration: none; font-weight: 600;">{{ config('brand.support_email') }}</a>
        </p>

    </td>
    </tr>

    {{-- Footer --}}
    <tr>
    <td style="background-color: #f8fafc; padding: 20px 40px; text-align: center; border-radius: 0 0 8px 8px; border: 1px solid #e2e8f0; border-top: none;">
        <p style="margin: 0; color: #94a3b8; font-size: 13px;">&copy; {{ date('Y') }} {{ config('brand.name') }}. All rights reserved.</p>
        <p style="margin: 6px 0 0; color: #94a3b8; font-size: 12px;">{{ config('brand.footer_credit') }}</p>
    </td>
    </tr>

</table>
</td>
</tr>
</table>

</body>
</html>
