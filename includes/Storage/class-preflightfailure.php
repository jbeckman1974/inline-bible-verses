<?php
/**
 * Validation of site-local edition records.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

require_once __DIR__ . '/class-editionsource.php';
require_once __DIR__ . '/class-editioncontent.php';

/** Fixed diagnostic for a failed validation or database operation. */
final class PreflightFailure extends \RuntimeException {}
