<?php

namespace App\Support\Mail;

/**
 * The `mailto:` link to a contact's address (FEAT-241). An address that passes `ContactEmails::isSendableAddress()` can
 * still hold `?`, `&` or `=` in its local part (`a?bcc=evil@client.test`); put in a link as it is, that would add a
 * hidden Bcc or subject. Each side of the last `@` is percent-encoded, so the link names exactly one recipient.
 */
final class MailtoLink
{
    public static function to(string $address): string
    {
        $address = mb_strtolower(trim($address));
        $at = strrpos($address, '@');

        if ($at === false) {
            return 'mailto:'.rawurlencode($address);
        }

        return 'mailto:'.rawurlencode(substr($address, 0, $at)).'@'.rawurlencode(substr($address, $at + 1));
    }
}
