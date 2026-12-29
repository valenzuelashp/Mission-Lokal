<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Resident Account Credentials</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f8fafc; padding: 30px 20px; color: #334155;">
    <div style="max-width: 600px; margin: 0 auto; background: #ffffff; padding: 40px; border-radius: 12px; border: 1px solid #e2e8f0;">
        <h2 style="color: #0f172a;">Your resident account is ready</h2>
        <p>Hello <strong>{{ $user->first_name }}</strong>,</p>
        <p>Your barangay administrator created or enabled your Mission-Lokal resident account.</p>
        <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 24px; margin: 24px 0;">
            <p><strong>Account ID:</strong> <code>{{ $user->account_id }}</code></p>
            <p><strong>Temporary password:</strong> <code>{{ $rawPassword }}</code></p>
        </div>
        <p>At sign-in, verify access to this email address with the one-time code. You must then create a new password before using the resident portal.</p>
        <p><a href="{{ url('/login') }}">Sign in to Mission-Lokal</a></p>
        <p>If you did not expect this account, contact your barangay administrator.</p>
    </div>
</body>
</html>
