{{-- Every live category page, from the database. This list used to be typed
     out by hand, so it went stale: it linked /product-category/men-skin-care
     (404) and skin-care6 (a redirect) and never learnt about Make-up or Mask. --}}
<ul>
    @foreach (\App\Support\CategoryMetaResolver::all() as $liveCategory)
        <li><a href="{{ $liveCategory['url'] }}">{{ $liveCategory['name'] }}</a></li>
    @endforeach
</ul>
{{-- The published product-type pages, biggest first (CollectionMetaResolver). --}}
@php($liveTypes = \App\Support\CollectionMetaResolver::all(\App\Support\CollectionMetaResolver::TYPE))
@if (!empty($liveTypes))
    <h3>Shop by type</h3>
    <ul>
        @foreach ($liveTypes as $liveType)
            <li><a href="{{ $liveType['url'] }}">{{ $liveType['name'] }}</a> ({{ $liveType['count'] }})</li>
        @endforeach
    </ul>
@endif
