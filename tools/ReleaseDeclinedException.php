<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tools;

/**
 * The automation will not release; a person has to choose the version.
 */
final class ReleaseDeclinedException extends \RuntimeException {}
