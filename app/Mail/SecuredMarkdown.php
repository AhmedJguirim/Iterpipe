<?php

namespace App\Mail;

use Illuminate\Mail\Markdown;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

/**
 * Markdown renderer for every mail of the app. User text is interpolated through `{{ }}` and CommonMark would turn it
 * into links or images afterwards, so the HTML part is always rendered with the framework's secured encoding
 * (`Markdown::withSecuredEncoding()`: entities, and `\`, `[`, `]` escaped), whatever the global flag says. The flag is
 * switched on only while the HTML part renders and given back afterwards; the plain text part (`renderText()`) is not
 * touched. The class is the one place that guarantees the secured encoding, and the framework's own encoder is pinned
 * by `MailMarkdownInjectionTest`.
 */
class SecuredMarkdown extends Markdown
{
    /**
     * @param  string  $view
     * @param  array<string, mixed>  $data
     * @param  CssToInlineStyles|null  $inliner
     */
    public function render($view, array $data = [], $inliner = null)
    {
        $securedEncoding = static::$withSecuredEncoding;
        static::$withSecuredEncoding = true;

        try {
            return parent::render($view, $data, $inliner);
        } finally {
            static::$withSecuredEncoding = $securedEncoding;
        }
    }
}
