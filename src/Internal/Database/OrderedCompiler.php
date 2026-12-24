<?php

declare(strict_types=1);

namespace Componenta\Cycle\Internal\Database;

use Cycle\Database\Driver\CompilerInterface;

/** @internal Native Cycle dialect with SQL-ordered SELECT bindings. */
interface OrderedCompiler extends CompilerInterface {}
