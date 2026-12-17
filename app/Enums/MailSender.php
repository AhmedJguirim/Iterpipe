<?php

namespace App\Enums;

/**
 * The sending service a mail leaves through (FEAT-243). Main carries sign-in, security, alert, invitation, invoice and
 * task mail; Secondary carries quote emails and emails to contacts, with its own budgets. Internal: never shown to a user.
 */
enum MailSender: string
{
    case Main = 'main';
    case Secondary = 'secondary';
}
