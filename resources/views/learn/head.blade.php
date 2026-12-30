<link rel="canonical" href="{{ $meta['canonical'] }}">
@if($meta['noindex'] ?? false)
    <meta name="robots" content="noindex, follow">
@endif
<meta property="og:title" content="{{ $meta['title'] }}">
<meta property="og:description" content="{{ $meta['description'] }}">
<meta property="og:url" content="{{ $meta['canonical'] }}">
<meta property="og:type" content="{{ $meta['ogType'] ?? (isset($meta['schema']) ? 'article' : 'website') }}">
@if(isset($meta['schema']))
    <script type="application/ld+json">{!! json_encode($meta['schema'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !!}</script>
@endif
