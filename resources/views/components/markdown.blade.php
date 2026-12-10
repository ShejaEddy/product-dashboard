@props(['content' => '', 'ticket' => null, 'attachments' => []])
@php
    $sourceHtml = preg_match('~^\s*(?:<!doctype\s+html|<(?:html|body|div|p|table)\b)~i', $content);
    $html = $sourceHtml
        ? (new Symfony\Component\HtmlSanitizer\HtmlSanitizer((new Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig)->allowSafeElements()->allowRelativeLinks()->allowRelativeMedias()->allowMediaSchemes(['https','http','cid'])))->sanitize(preg_replace('~src=(["\'])!\[[^\]]*\]\(([^)]+)\)\1~i', 'src=$1$2$1', $content))
        : Illuminate\Support\Str::markdown($content, ['html_input' => 'strip', 'allow_unsafe_links' => false, 'max_nesting_level' => 30, 'renderer' => ['soft_break' => "<br>\n"]]);
    $document = new DOMDocument;
    $previousErrors = libxml_use_internal_errors(true);
    $document->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div id="markdown-content">'.$html.'</div></body></html>');
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);
    $embedded = [];
    $availableFiles = $ticket ? collect($ticket->payload['attachments'] ?? [])->merge(collect($ticket->comments)->reject(fn ($comment) => $comment['deleted'] ?? false)->flatMap(fn ($comment) => $comment['attachments'] ?? []))->unique('id') : collect();
    foreach (iterator_to_array($document->getElementsByTagName('img')) as $image) {
        $src = $image->getAttribute('src');
        $reference = explode('@', preg_replace('/^cid:/i', '', rawurldecode($src)))[0];
        $file = $availableFiles->first(fn ($file) => $reference === $file['name'] || (!empty($file['url']) && parse_url($file['url'], PHP_URL_PATH) === parse_url($src, PHP_URL_PATH)));
        if ($file) {
            $embedded[] = (string) $file['id'];
            $image->setAttribute('src', route('ticket.attachment', [$ticket->id, $file['id']]));
        } elseif (!str_starts_with($src, '/media/') && !preg_match('~^https?://~i', $src)) {
            $image->parentNode->replaceChild($document->createTextNode($image->getAttribute('alt') ?: __('Image unavailable')), $image);
            continue;
        }
        $image->setAttribute('loading', 'lazy');
        $image->setAttribute('referrerpolicy', 'no-referrer');
        $image->setAttribute('x-on:error', 'failed = true');
        $image->setAttribute('x-show', '!failed');
        $wrapper = $document->createElement($image->parentNode->nodeName === 'a' ? 'span' : 'a');
        if ($wrapper->nodeName === 'a') {
            $wrapper->setAttribute('href', $image->getAttribute('src'));
        }
        $wrapper->setAttribute('class', 'image-evidence');
        $wrapper->setAttribute('x-data', '{ failed: false }');
        $image->parentNode->replaceChild($wrapper, $image);
        $wrapper->appendChild($image);
        $fallback = $document->createElement('span');
        $fallback->appendChild($document->createTextNode(__('Image could not load. Open the ticket in YouTrack or add the image again.')));
        $fallback->setAttribute('class', 'helper image-error');
        $fallback->setAttribute('x-show', 'failed');
        $fallback->setAttribute('x-cloak', '');
        $fallback->setAttribute('role', 'alert');
        $wrapper->appendChild($fallback);
    }
    foreach ($document->getElementsByTagName('a') as $link) {
        $href = trim($link->getAttribute('href'));
        if (str_starts_with($href, '/') && ! str_starts_with($href, '//') && ! str_starts_with($href, '/media/') && !str_starts_with($href, '/tickets/')) {
            $link->setAttribute('href', 'https://bildaudigital.youtrack.cloud'.$href);
        }
        $link->setAttribute('target', '_blank');
        $link->setAttribute('rel', 'noopener noreferrer');
    }
    $html = '';
    foreach ($document->getElementById('markdown-content')->childNodes as $node) {
        $html .= $document->saveHTML($node);
    }
@endphp
<div {{ $attributes->class('markdown') }}>{!! $html !!}</div>

@if($ticket && count($attachments))<x-ticket-files :ticket="$ticket" :files="$attachments" :embedded="$embedded"/>@endif
