<x-mail::message>
# Hello {{ $user->full_name }}

For security reasons, please enter the below verification code to complete your
two-factor authentication and sign into the {{ config('app.name') }}.

<p style="text-align:center">Verification Code: <strong>{{ $code }}<strong></p>

**Note:** This code is valid for {{ config('auth.twoFa.email.code_expiration') }} minutes.
</x-mail::message>
