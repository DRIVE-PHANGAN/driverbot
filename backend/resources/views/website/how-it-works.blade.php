@extends('website.layout')
@php
    $t = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
    $p = fn ($key, $replace = []) => __('website_pages.'.$key, $replace, $locale);
@endphp
@section('source-page', 'how-it-works')
@section('no-contact', '1')
@section('content')
@if(!empty($cms_page))
    @include('website.partials.cms-blocks')
@else
<div class="information-page how-page">
    @include('website.partials.information-hero', ['heroKey' => 'how', 'sourceNode' => '193:4305'])
    <section class="information-container information-section" aria-labelledby="trip-heading" data-source-section="steps" data-source-node="193:4231">
        <p class="information-eyebrow">{{ $p('how.steps_kicker') }}</p>
        <h2 id="trip-heading">{{ $p('how.steps_title') }}</h2>
        <ol class="how-steps">
            @foreach(range(1, 4) as $step)
                <li><span class="how-step-number" aria-hidden="true">{{ $step }}</span><div><h3>{{ $p('how.step_'.$step.'_title') }}</h3><p>{{ $p('how.step_'.$step.'_body') }}</p></div></li>
            @endforeach
        </ol>
    </section>
    <div class="information-container information-section how-information-columns">
        <section aria-labelledby="requirements-heading" data-source-section="requirements" data-source-node="193:4250">
            <p class="information-eyebrow">{{ $p('how.requirements_kicker') }}</p><h2 id="requirements-heading">{{ $p('how.requirements_title') }}</h2>
            <ul class="requirements-list">
                @foreach(['documents', 'deposit', 'equipment', 'return'] as $requirement)
                    <li><img src="/website/icons/requirement-{{ $requirement }}.svg" width="28" height="28" alt=""><div><p class="requirement-label">{{ $p('how.'.$requirement.'_title') }}</p><p>{{ $p('how.'.$requirement.'_body') }}</p></div></li>
                @endforeach
            </ul>
        </section>
        <section aria-labelledby="faq-heading" data-source-section="faq" data-source-node="193:4272">
            <p class="information-eyebrow">{{ $p('how.faq_kicker') }}</p><h2 id="faq-heading">{{ $p('how.faq_title') }}</h2>
            <div class="information-faq">
                @foreach(range(1, 4) as $question)
                    <details data-disclosure><summary>{{ $p('how.faq_'.$question.'_question') }}<span aria-hidden="true">+</span></summary><div class="information-faq-answer"><p>{{ $p('how.faq_'.$question.'_answer') }}@if($question === 2) <a href="{{ $website['support']['support_url'] ?? $navigation['contact'] }}" @if(!empty($website['support']['support_url'])) rel="noopener noreferrer" data-contact-channel="telegram" @endif>{{ $t('cancel_support') }}</a>@endif</p></div></details>
                @endforeach
            </div>
            <a class="button button-primary information-help-link" href="{{ $website['support']['support_url'] ?? $navigation['contact'] }}" @if(!empty($website['support']['support_url'])) rel="noopener noreferrer" data-contact-channel="telegram" @endif>{{ $p('how.ask_team') }}</a>
        </section>
    </div>
    @include('website.partials.information-cta')
</div>
@endif
@endsection
