<?php

declare(strict_types=1);

namespace App\Erp\EInvoice;

/** The file is no (readable) e-invoice, or one the workspace issued itself. The message is a translatable English sentence. */
final class NotAnEInvoiceException extends \RuntimeException
{
}
