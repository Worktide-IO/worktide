<?php

declare(strict_types=1);

namespace App\Erp\Banking;

/** The upload is no camt message; the message is a translation template (validators domain). */
final class NotACamtFileException extends \RuntimeException {}
