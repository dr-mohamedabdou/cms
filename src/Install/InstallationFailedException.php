<?php

declare(strict_types=1);

namespace Cms\Install;

/**
 * The installation could not be completed and was rolled back. The message is
 * safe to show to the operator (no credentials, no SQL).
 */
final class InstallationFailedException extends \RuntimeException {}
