<?php

namespace App\Policies;

/**
 * See TenantModelPolicy for what each role can do: every role sees recurring invoice templates, members, admins and the
 * owner create and update them, only admins and the owner delete them. No export ability exists yet.
 */
class RecurringInvoicePolicy extends TenantModelPolicy {}
