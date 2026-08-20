<?php

declare(strict_types=1);

namespace Mlevent\Fatura\Exceptions;

/**
 * The portal accepted a draft creation request, but the server-generated UUID
 * could not be correlated safely. Retrying may create a duplicate.
 */
class DraftCorrelationException extends ApiException {}
