@php
    $providerMode = $providerMode ?? 'login';
    $connectedProviders = $connectedProviders ?? [];
@endphp
<div class="customer-provider-buttons">
    @foreach($providers as $provider)
        @continue(!in_array($provider['id'], ['google', 'telegram'], true))
        @php
            $providerId = $provider['id'];
            $providerEnabled = ($provider['enabled'] ?? false) === true;
            $providerConnected = in_array($providerId, $connectedProviders, true);
            $providerText = $providerConnected ? $a('provider_connected', ['provider' => $providerId === 'google' ? 'Google' : 'Telegram']) : $a('continue_'.$providerId);
        @endphp
        @if($providerEnabled && !$providerConnected && $providerMode === 'link')
            <form method="post" action="{{ $provider['link_url'] }}">@csrf
                <button class="customer-provider-button customer-provider-{{ $providerId }}" type="submit" data-provider="{{ $providerId }}">
                    @if($providerId === 'google')<img src="/website/auth/google-g.png" alt="" width="18" height="18">@else<span class="customer-provider-spacer" aria-hidden="true"></span>@endif
                    <span>{{ $providerText }}</span>
                </button>
            </form>
        @elseif($providerEnabled && !$providerConnected)
            <a class="customer-provider-button customer-provider-{{ $providerId }}" href="{{ $provider['start_url'] }}" data-provider="{{ $providerId }}">
                @if($providerId === 'google')<img src="/website/auth/google-g.png" alt="" width="18" height="18">@else<span class="customer-provider-spacer" aria-hidden="true"></span>@endif
                <span>{{ $providerText }}</span>
            </a>
        @else
            <button class="customer-provider-button customer-provider-{{ $providerId }}" type="button" disabled data-provider="{{ $providerId }}" @unless($providerConnected) aria-describedby="customer-provider-availability" @endunless>
                @if($providerId === 'google')<img src="/website/auth/google-g.png" alt="" width="18" height="18">@else<span class="customer-provider-spacer" aria-hidden="true"></span>@endif
                <span>{{ $providerText }}</span>
            </button>
        @endif
    @endforeach
</div>
