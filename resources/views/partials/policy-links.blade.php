{{-- The one-policy-per-page trust pages (seo-ai-9), from the database so a
     page the owner switches off disappears with it. An answer engine asked
     "what is Suglow's return policy" needs one short address to cite, and the
     crawler HTML is where it finds the link. --}}
@php($policyPages = \App\Support\TrustPages::links())
@if (!empty($policyPages))
    <p>
        @foreach ($policyPages as $policyPage)
            <a href="{{ $policyPage['url'] }}">{{ $policyPage['title'] }}</a>{{ $loop->last ? '' : ' · ' }}
        @endforeach
    </p>
@endif
