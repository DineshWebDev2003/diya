<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Password Reset OTP — Diya Matrimony</title>
</head>
<body style="margin:0;padding:0;background:#FAF3EA;font-family:'Segoe UI',Tahoma,Arial,sans-serif;color:#2D090F;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:linear-gradient(180deg,#3B000B 0%,#4A000E 55%,#2D090F 100%);">
    <tr>
      <td align="center" style="padding:44px 16px;">
        <table width="540" cellpadding="0" cellspacing="0" style="max-width:540px;width:100%;background:#FDF9F4;border-radius:24px;overflow:hidden;box-shadow:0 24px 64px rgba(0,0,0,0.45);border:1px solid #E5C9A8;">

          <!-- Top Gold Accent -->
          <tr>
            <td style="height:6px;background:linear-gradient(90deg,#740018 0%,#F89F4D 50%,#740018 100%);"></td>
          </tr>

          <!-- Royal Header Banner -->
          <tr>
            <td align="center" style="background:linear-gradient(135deg,#740018 0%,#4A000E 100%);padding:34px 32px 28px;">
              <img src="https://diyamatrimony.in/logo-mark.webp" alt="Diya Matrimony" width="64" height="64" style="display:block;margin:0 auto 10px;border-radius:14px;background:#FAF3EA;padding:4px;">
              <div style="font-size:22px;font-weight:700;color:#F6DFC4;letter-spacing:0.3px;">Diya Matrimony</div>
              <div style="font-size:10px;font-weight:600;color:#F89F4D;letter-spacing:3px;margin-top:4px;text-transform:uppercase;">Match · Connect · Marry</div>
            </td>
          </tr>

          <!-- Greeting & Title -->
          <tr>
            <td align="center" style="padding:32px 32px 12px;">
              <span style="display:inline-block;background:#FAF3EA;border:1px solid #E5C9A8;border-radius:999px;padding:5px 14px;font-size:11px;font-weight:700;color:#740018;letter-spacing:1px;text-transform:uppercase;">
                Password Reset Verification
              </span>
              <h1 style="font-size:24px;color:#4A000E;margin:14px 0 8px;font-weight:700;">Your One-Time Password</h1>
              <p style="font-size:14px;color:#5E4B43;margin:0;line-height:1.65;">
                Hello <strong style="color:#2D090F;">{{ $user->name }}</strong>,<br>
                Enter the 6-digit verification code below to reset your Diya Matrimony account password.
              </p>
            </td>
          </tr>

          <!-- OTP Card Box -->
          <tr>
            <td align="center" style="padding:20px 32px;">
              <div style="background:linear-gradient(135deg,#4A000E 0%,#740018 100%);border:2px solid #F89F4D;border-radius:18px;padding:24px 20px;box-shadow:0 12px 28px rgba(116,0,24,0.22);">
                <div style="font-size:38px;font-weight:800;color:#F89F4D;letter-spacing:12px;font-family:'Courier New',Courier,monospace;padding-left:12px;">
                  {{ $otp }}
                </div>
                <div style="margin-top:10px;font-size:12px;color:#F5EBDD;letter-spacing:0.5px;">
                  Valid for <strong>10 minutes</strong> only
                </div>
              </div>
            </td>
          </tr>

          <!-- Security Tip -->
          <tr>
            <td style="padding:8px 32px 28px;">
              <div style="background:#FAF3EA;border:1px solid #EAD8C7;border-radius:14px;padding:14px 18px;">
                <p style="font-size:12.5px;color:#5E4B43;margin:0;line-height:1.65;">
                  <strong style="color:#740018;">Security Notice:</strong> Never share this OTP with anyone. Diya Matrimony staff will never ask you for your password or OTP. If you did not request a password reset, you can safely ignore this email.
                </p>
              </div>
            </td>
          </tr>

          <!-- Footer -->
          <tr>
            <td align="center" style="background:#FAF3EA;padding:22px 32px 28px;border-top:1px solid #EAD8C7;">
              <p style="font-size:13px;font-weight:700;color:#4A000E;margin:0 0 6px;">Diya Matrimony</p>
              <p style="font-size:12px;color:#846E65;margin:0;line-height:1.6;">
                <a href="https://diyamatrimony.in" style="color:#740018;text-decoration:none;font-weight:600;">Home</a>
                &nbsp;·&nbsp;
                <a href="https://diyamatrimony.in/pricing" style="color:#740018;text-decoration:none;font-weight:600;">Plans</a>
                &nbsp;·&nbsp;
                <a href="https://diyamatrimony.in/contact" style="color:#740018;text-decoration:none;font-weight:600;">Support</a>
              </p>
              <p style="font-size:11px;color:#9B867C;margin:12px 0 0;">
                © {{ date('Y') }} Diya Matrimony. All rights reserved.
              </p>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
