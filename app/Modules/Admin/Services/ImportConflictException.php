<?php

namespace App\Modules\Admin\Services;

use RuntimeException;

/** A product's override changed between reading and writing an import. */
final class ImportConflictException extends RuntimeException {}
