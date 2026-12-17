@extends('website.layout')
@php
    $t = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
@endphp
@section('no-contact', '1')
@if($policy === 'contact')
@section('source-page', 'contact')
@endif
@if($policy === 'terms')
@section('v2-footer-page', 'terms')
@endif
@if(config('website.design') === 'v2' && empty($cms_page) && ($policy === 'contact' || !empty($rentalTermsPartial)))
@section('v2-body-class', 'v2-page-'.$policy.' v2-has-page-bg')
@endif
@section('content')
@if(config('website.design') === 'v2' && empty($cms_page) && $policy === 'contact')
    <div class="v2-scope v2-page-bg" aria-hidden="true"><picture><source media="(max-width:760px)" srcset="{{ app(\App\Domain\Website\WebsiteImages::class)->src('contactBg', 'card') }}"><img src="{{ app(\App\Domain\Website\WebsiteImages::class)->src('contactBg') }}" alt="" fetchpriority="high"></picture></div>
    <div class="v2-scope v2-contact">@include('website.v2.contact.'.$locale)</div>
@elseif(config('website.design') === 'v2' && !empty($rentalTermsPartial))
    @include('website.v2.terms')
@elseif(!empty($cms_page))
    @include('website.partials.cms-blocks')
    @if($policy === 'contact' && !empty($contactForm['draft']))<div class="container section">@include('website.partials.contact-draft')</div>@endif
@else
@if($policy === 'contact')
    @include('website.partials.contact-page')
@else
<section class="container policy-page"><p class="eyebrow">{{ $website['name'] }}</p><h1 class="page-title">{{ $t($policy === 'contact' ? 'contact_heading' : $policy) }}</h1>
    @if(!empty($rentalTermsPartial))
        @include($rentalTermsPartial)
    @elseif($website['demo'] && $policy !== 'contact')
        <div class="policy-content">{{ $t('preview_policy') }}</div>
    @elseif($policyContent)
        <div class="policy-content">{{ $policyContent }}</div>
    @elseif($policy !== 'contact')
        <div class="notice-panel"><p>{{ $t('policy_pending') }}</p></div>
    @endif
    @if($policy === 'contact')@include('website.partials.contacts')@endif
</section>
@endif
@endif
@endsection
