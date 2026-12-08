@component('mail::message')
# Order Notification

Hello {{ $name }},

Order ID : {{$orderId}}

{{$message}}

Thanks,<br>
{{ config('app.name') }}
@endcomponent
