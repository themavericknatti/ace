<?php

namespace Ace\Exceptions;

use RuntimeException;

/**
 * Thrown when the Vite manifest exists but does not contain a requested entrypoint.
 */
class ViteManifestException extends RuntimeException
{
}
