<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;background:#101f35;color:#ffffff;font-family:Arial,Helvetica,sans-serif">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#101f35">
<tr><td align="center" style="padding:28px 12px">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:520px">
<tr><td style="padding:0 8px 18px;font-size:23px;font-weight:bold;color:#fff">Scrapify <span style="color:#f5c66c">Auction</span></td></tr>
<tr><td align="center" style="background:#1a2a42;border:1px solid #34445c;border-radius:18px;padding:26px 24px">
<img src="{{ $message->embed(resource_path('illustrations/password-lock.png')) }}" width="200" height="125" alt="" style="display:block;border:0">
<h1 style="font-size:27px;line-height:1.2;margin:12px 0;color:#fff">Reset your password</h1>
<p style="font-size:16px;line-height:1.6;color:#d4deeb;margin:0 0 24px">We received a request to reset your Scrapify Auctions password.</p>
<a href="{{ $link }}" style="display:inline-block;background:#b83a00;color:#fff;text-decoration:none;font-weight:bold;border-radius:28px;padding:14px 28px">Reset password</a>
<p style="font-size:13px;color:#b9c8db;margin:20px 0 0">This link expires in 60 minutes.</p>
</td></tr>
<tr><td style="padding:20px 8px;color:#c3cede;font-size:14px;line-height:1.6">
<strong style="color:#fff">Didn't request this?</strong><br>Ignore this email. Your password will remain unchanged.
</td></tr>
</table></td></tr></table>
</body></html>
