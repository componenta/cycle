<?php

declare(strict_types=1);

namespace Componenta\Cycle\Query;

/**
 * Marker for paginated queries that require an exact total row count.
 *
 * A page without this marker uses a separate existence query to
 * find out whether there is another row beyond the page.
 */
interface RequiresTotalCountInterface
{
}
