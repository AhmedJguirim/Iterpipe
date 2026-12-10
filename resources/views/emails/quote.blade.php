<x-mail::message>
@foreach ($paragraphs as $paragraph)
{{ $paragraph }}

@endforeach
Quote {{ $quoteNumber }} from {{ $organizationName }} is attached as a PDF.
</x-mail::message>
