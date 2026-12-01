@php($logoUrl = shop_logo_url())
@if($logoUrl)
    <img src="{{ $logoUrl }}" alt="" class="{{ $class ?? 'brand-mark' }} shop-logo-image">
@else
    <div class="{{ $class ?? 'brand-mark' }}" aria-hidden="true">S</div>
@endif
