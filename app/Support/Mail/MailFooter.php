<?php

namespace App\Support\Mail;

use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

/**
 * The "About us" footer (FEAT-244): who runs the mail service and where to report abuse, read from `mail.footer`
 * and added by `MailEventSubscriber` to the finished message of every mail the main sender carries, so no mail class
 * can forget it and a mail queued before a deploy still gets it. Only string bodies are touched (a missing part is not
 * created), configured values are escaped in HTML and cut to one clean line in text, a value that is not set prints no
 * line and with nothing to print the message is left as it is. Adding it twice to the same message changes nothing.
 */
final class MailFooter
{
    public static function addTo(Email $message): void
    {
        $lines = self::lines();

        if ($lines === []) {
            return;
        }

        $html = $message->getHtmlBody();
        $text = $message->getTextBody();
        $newHtml = is_string($html) ? self::withHtml($html, $lines) : null;
        $newText = is_string($text) ? self::withText($text, $lines) : null;

        if ($newHtml !== null) {
            $message->html($newHtml, $message->getHtmlCharset() ?? 'utf-8');
        }

        if ($newText !== null) {
            $message->text($newText, $message->getTextCharset() ?? 'utf-8');
        }
    }

    /**
     * @param  list<string>  $lines
     */
    private static function withHtml(string $html, array $lines): ?string
    {
        $footer = '<div style="max-width: 570px; margin: 0 auto; padding: 16px; font-family: Arial, Helvetica, sans-serif; font-size: 12px; line-height: 1.5; color: #6b7280; text-align: center;"><strong>About us</strong><br>'
            .implode('<br>', array_map(fn (string $line): string => e($line), $lines))
            .'</div>'."\n";

        if (str_contains($html, $footer)) {
            return null;
        }

        $position = strripos($html, '</body>');

        return $position === false ? $html.$footer : substr_replace($html, $footer, $position, 0);
    }

    /**
     * @param  list<string>  $lines
     */
    private static function withText(string $text, array $lines): ?string
    {
        $block = "About us\n".implode("\n", $lines)."\n";

        if (str_ends_with($text, "\n\n".$block)) {
            return null;
        }

        return rtrim($text)."\n\n".$block;
    }

    /**
     * The lines without the heading, unescaped; an empty list means no footer.
     *
     * @return list<string>
     */
    private static function lines(): array
    {
        $lines = [];

        if (($name = self::value('name')) !== null) {
            $appName = self::clean((string) config('app.name'));
            $lines[] = 'Sent through '.$appName.', a service of '.$name;
        }

        foreach (['address' => 'Address', 'phone' => 'Phone', 'email' => 'Email'] as $key => $label) {
            if (($value = self::value($key)) !== null) {
                $lines[] = $label.': '.$value;
            }
        }

        $abuseContact = self::value('abuse_contact');

        if ($abuseContact !== null) {
            $abuseName = self::value('abuse_name');
            $lines[] = 'Report abuse: '.($abuseName !== null ? $abuseName.', ' : '').$abuseContact;
        }

        return $lines;
    }

    private static function value(string $key): ?string
    {
        $value = config("mail.footer.$key");

        if (! is_string($value)) {
            return null;
        }

        $value = self::clean($value);

        return $value === '' ? null : $value;
    }

    private static function clean(string $value): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        return Str::squish((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
    }
}
