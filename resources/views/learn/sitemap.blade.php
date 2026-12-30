<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
@foreach($paths as $path)
    <url><loc>{{ \App\Support\PublicSeo::sharedUrl($path) }}</loc></url>
@endforeach
@foreach($entries as $entry)
    <url><loc>{{ \App\Support\PublicSeo::sharedUrl($entry->path()) }}</loc><lastmod>{{ $entry->published_at->toDateString() }}</lastmod></url>
@endforeach
</urlset>
