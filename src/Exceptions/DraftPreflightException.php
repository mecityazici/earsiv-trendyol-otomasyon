<?php

declare(strict_types=1);

namespace Mlevent\Fatura\Exceptions;

/** A draft request failed before the mutating GIB create call was sent. */
class DraftPreflightException extends ApiException {}
