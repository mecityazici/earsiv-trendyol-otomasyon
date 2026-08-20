<?php

declare(strict_types=1);

namespace Mlevent\Fatura\Exceptions;

/**
 * GIB reported a rejected create operation in its decoded response. This name
 * describes the portal response, not proof that no remote side effect occurred:
 * callers must not automatically retry. Only DraftPreflightException proves the
 * mutating request was never sent.
 */
class DraftRejectedException extends ApiException {}
