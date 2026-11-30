<x-mail::message>
@if($securitySettings)
# Security Settings Verification Code
@else
# Password Reset Request
@endif

<p style="font-size: 15px; color: #4b5563; line-height: 1.6;">
    Hello,
</p>

<p style="font-size: 15px; color: #4b5563; line-height: 1.6;">
    @if($securitySettings)
    We received a request to verify your identity before accessing or updating your <strong>Mission-Lokal</strong> security settings. Use the secure verification code below to continue:
    @else
    We received a request to reset the password for your <strong>Mission-Lokal</strong> community account. Use the secure verification code below to proceed with your request:
    @endif
</p>

<div style="background: linear-gradient(135deg, #eff6ff 0%, #dbeafe 100%); border: 1px solid #bfdbfe; border-left: 4px solid #2563eb; border-radius: 8px; padding: 28px; text-align: center; margin: 28px 0; box-shadow: 0 2px 4px rgba(0, 0, 0, 0.02);">
    <span style="font-size: 11px; text-transform: uppercase; letter-spacing: 2px; color: #1d4ed8; font-weight: 700; display: block; margin-bottom: 10px;">Secure Verification Code</span>
    <span style="font-size: 38px; font-weight: 800; letter-spacing: 8px; color: #1e3a8a; font-family: monospace; display: inline-block; text-indent: 8px;">{{ $otp }}</span>
</div>

<div style="background-color: #f9fafb; border-left: 3px solid #d1d5db; padding: 12px 16px; border-radius: 4px; margin-bottom: 24px;">
    <p style="font-size: 13px; color: #4b5563; margin: 0; line-height: 1.5;">
        ⏳ This code will expire in <strong>15 minutes</strong>. For your security, never share this code with anyone, including barangay personnel.
    </p>
</div>

<hr style="border: none; border-top: 1px solid #e5e7eb; margin: 24px 0;" />

<p style="font-size: 12px; color: #9ca3af; line-height: 1.5;">
    @if($securitySettings)
    If you did not request access to or changes to your security settings, you can safely ignore this email. Your password and account settings have not been changed.
    @else
    If you did not request a password reset, you can safely ignore this email. Your account remains completely secure.
    @endif
</p>

<div style="margin-top: 24px;">
    <p style="font-size: 14px; color: #374151; margin: 0;">
        Regards,<br>
        <strong style="color: #2563eb;">{{ config('app.name') }} </strong>
    </p>
</div>
</x-mail::message>