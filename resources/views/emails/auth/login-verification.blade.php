<x-mail::message>
# Confirm this sign-in

A sign-in to your Mission-Lokal account was requested from **{{ $browser }} on {{ $device }}** (IP: {{ $ipAddress }}).

Use this one-time code to approve it:

<x-mail::panel>
<div style="font-size: 30px; font-weight: bold; letter-spacing: 8px; text-align: center;">{{ $code }}</div>
</x-mail::panel>

The code expires in 10 minutes. If you did not request this sign-in, do not share the code. Your current session will remain active.

{{ config('app.name') }}
</x-mail::message>
