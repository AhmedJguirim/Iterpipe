<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by `App\Services\Invoices\RecurringInvoices` when a change to a recurring invoice is refused. The message is
 * meant for the user.
 */
class RecurringInvoiceRefused extends RuntimeException {}
