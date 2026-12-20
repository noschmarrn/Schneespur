{{ __('notification.greeting', ['name' => $customer->greetingName()]) }}

{{ __('notification.portal_reset_body') }}

{{ __('notification.portal_reset_button') }}: {!! $url !!}

{{ __('notification.portal_reset_hint', ['minutes' => $minutes]) }}

{{ __('notification.regards') }}
