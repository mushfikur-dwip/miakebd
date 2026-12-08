@component('mail::message')
# Your sign-in code

**{{ $code }}**

Enter this code to finish signing in to {{ config('app.name') }}. It works for {{ \App\Support\StaffLoginOtp::TTL_MINUTES }} minutes.

If you did not just try to sign in, someone has your password: change it now from your profile.

Thanks,
{{ config('app.name') }}
@endcomponent
