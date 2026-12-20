<x-mail::message>
{{ __('notification.greeting', ['name' => $customer->greetingName()]) }}

{{ __('notification.portal_reset_body') }}

<x-mail::button :url="$url">
{{ __('notification.portal_reset_button') }}
</x-mail::button>

{{ __('notification.portal_reset_hint', ['minutes' => $minutes]) }}

{{ __('notification.regards') }}
</x-mail::message>
