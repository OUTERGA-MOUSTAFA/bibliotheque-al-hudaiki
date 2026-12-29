<x-mail::message>
# {{ __('Bonjour :prenom,', ['prenom' => $prenom]) }}

@if ($changement)
{{ __('Pour utiliser cette nouvelle adresse sur votre compte de la bibliothèque, saisissez ce code :') }}
@else
{{ __('Pour confirmer l\'adresse e-mail de votre compte de la bibliothèque, saisissez ce code :') }}
@endif

<x-mail::panel>
<div style="font-size: 30px; font-weight: 700; letter-spacing: 8px; text-align: center; direction: ltr;">{{ $code }}</div>
</x-mail::panel>

{{ __('Ce code est valable :minutes minutes.', ['minutes' => $minutes]) }}
{{ __("Si vous n'avez rien demandé, ignorez cet e-mail : rien ne changera.") }}

{{ __('Bibliothèque Al Hudaiki') }}
</x-mail::message>
