{{-- Matches the visible Vue article: readable video descriptions/transcripts
     and real player URLs are available even without the storefront bundle. --}}
@foreach ($videos as $index => $video)
    @php
        [$videoWidth, $videoHeight] = array_map('floatval', explode(':', $video['aspect_ratio']));
        $videoMaxWidth = max(200, (int) round(720 * $videoWidth / $videoHeight));
        $providerName = ['youtube' => 'YouTube', 'facebook' => 'Facebook', 'tiktok' => 'TikTok'][$video['provider']];
    @endphp
    <figure id="video-{{ $index + 1 }}" style="margin:24px 0;overflow-wrap:anywhere">
        @if ($video['title'] !== '')
            <h2>{{ $video['title'] }}</h2>
        @endif
        <div style="position:relative;width:100%;max-width:{{ $videoMaxWidth }}px;{{ $video['provider'] === 'youtube' ? 'min-height:200px;' : '' }}aspect-ratio:{{ $videoWidth }}/{{ $videoHeight }};margin-inline:auto">
            <iframe src="{{ $video['embed_url'] }}" title="{{ $video['title'] ?: $providerName . ' video' }}"
                loading="lazy" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"
                allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share; fullscreen"
                style="position:absolute;inset:0;width:100%;height:100%;border:0"></iframe>
        </div>
        <figcaption>
            @if ($video['description'] !== '')
                <p style="white-space:pre-line">{{ $video['description'] }}</p>
            @endif
            <a href="{{ $video['url'] }}" target="_blank" rel="noopener noreferrer">Watch on {{ $providerName }}</a>
            @if ($video['upload_date'] !== '')
                <span>Uploaded <time datetime="{{ $video['upload_date'] }}">{{ $video['upload_date'] }}</time></span>
            @endif
        </figcaption>
        @if ($video['transcript'] !== '')
            <details>
                <summary>Video transcript / ভিডিওর লিখিত বক্তব্য</summary>
                <p style="white-space:pre-wrap">{{ $video['transcript'] }}</p>
            </details>
        @endif
    </figure>
@endforeach
